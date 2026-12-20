<?php

namespace App\Features\Payments\Services;

use App\Models\GatewayRefundEntry;
use App\Models\Payment;
use App\Models\PaymentReconciliation;
use App\Models\Refund;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Per-entry gateway refund ledger: the single write path for every
 * gateway refund signal (webhook, refresh list/single poll, gateway
 * POST response, manual confirmation, mark-failed, accept, adjust).
 *
 * Design:
 *  - Each gateway entry (original, duplicate, unmatched, manual) is
 *    its own gateway_refund_entries row, unique on
 *    (gateway, gateway_entry_id) where an id is present. Corrections
 *    update only their own entry; duplicate amount changes update
 *    only the duplicate entry; nothing is folded into a scalar.
 *  - Invariants are sums over entries: reserved = processed amount
 *    else max pending amount; accounted = sum of accounted_amount;
 *    total money out per payment = entries across all its refunds
 *    plus unmatched entries. New refunds are capped so
 *    processed + reserved never exceeds the payment amount.
 *  - refunds.gateway_amount is a derived, synced summary kept for
 *    compatibility/presenters: the processed-entry sum once the
 *    original entry has processed (the accept-able gateway total —
 *    a still-pending duplicate is NOT included, so accepting can
 *    never settle pending money), otherwise the pending/duplicate
 *    exposure (max pending total, plus processed duplicates on top
 *    of a still-pending original). Null when it merely restates the
 *    requested/accounted amount with no discrepancy.
 *  - A dismissed entry (admin proof) reserves and totals only its
 *    accounted part: it is excluded from processed/accept totals
 *    and never resurrects via a same-amount/status replay, a
 *    correction on another entry, accept, or refresh. Any amount
 *    or status change on the dismissed entry itself (pending
 *    increase, processed landing, failed->pending, ...) supersedes
 *    the dismissal (resolution cleared, caller re-flags and the
 *    entry re-reserves at its new maximum). A processed entry
 *    never downgrades on a late pending/failed signal.
 */
class GatewayRefundLedger
{
    public static function tableExists(): bool
    {
        static $exists = null;

        return $exists ??= Schema::hasTable('gateway_refund_entries');
    }

    public static function hasIdentityEvidenceColumn(): bool
    {
        static $exists = null;

        return $exists ??= self::tableExists()
            && Schema::hasColumn('gateway_refund_entries', 'identity_evidence');
    }

    /**
     * Top-level money transaction with deadlock/serialization retry.
     *
     * Lock ordering for every refund-money unit (documented contract):
     *   payment -> refunds (id asc) -> gateway entries (id asc)
     *   -> reconciliation records (id asc) -> invoice -> receipt.
     * Units lock the payment graph in that order via
     * lockPaymentGraph() before mutating anything, so concurrent
     * dismiss/adjust/manual-confirm/webhook/accept/refresh on one
     * payment serialize instead of deadlocking or interleaving stale
     * reads. Residual deadlocks (e.g. a foreign-entry unique race
     * across two payments) and unique-violation races on entry/record
     * creation retry the WHOLE unit with fresh reads — never a single
     * statement inside an aborted transaction. Nested calls (already
     * inside a unit) run as a savepoint; the outermost unit owns the
     * retry. Callbacks must therefore re-read state, never rely on
     * models captured before the unit started.
     */
    public static function transact(callable $callback, int $attempts = 5): mixed
    {
        if (DB::transactionLevel() > 0) {
            return DB::transaction($callback);
        }
        $attempt = 0;
        while (true) {
            $attempt++;
            try {
                return DB::transaction($callback);
            } catch (\Throwable $e) {
                if ($attempt >= $attempts || !self::isRetryableConcurrencyError($e)) {
                    throw $e;
                }
                usleep(20000 * $attempt);
            }
        }
    }

    public static function isRetryableConcurrencyError(\Throwable $e): bool
    {
        $sqlState = $e instanceof QueryException
            ? (string) ($e->errorInfo[0] ?? $e->getCode())
            : (string) $e->getCode();
        if (in_array($sqlState, ['40P01', '40001', '23505'], true)) {
            return true;
        }
        $message = strtolower($e->getMessage());

        return str_contains($message, 'deadlock')
            || str_contains($message, 'serialization failure')
            || str_contains($message, 'database is locked')
            || str_contains($message, 'database table is locked');
    }

    /**
     * Lock one payment's whole refund graph in the documented order
     * (payment -> refunds id asc -> entries id asc -> records id
     * asc). Must be called inside transact() before any mutation in
     * the unit. Returns the locked payment (null when it no longer
     * exists) and the locked refunds keyed by id.
     *
     * @return array{payment: ?Payment, refunds: \Illuminate\Support\Collection<int, Refund>}
     */
    public function lockPaymentGraph(?int $paymentId): array
    {
        if ($paymentId === null) {
            return ['payment' => null, 'refunds' => collect()];
        }
        $payment = Payment::whereKey($paymentId)->lockForUpdate()->first();
        if (!$payment) {
            return ['payment' => null, 'refunds' => collect()];
        }
        $refunds = Refund::where('payment_id', $payment->id)
            ->orderBy('id')->lockForUpdate()->get();
        if (self::tableExists()) {
            GatewayRefundEntry::where('payment_id', $payment->id)
                ->orderBy('id')->lockForUpdate()->get();
            if ($refunds->isNotEmpty()) {
                // Entries attached to this payment's refunds but with
                // a stale/null payment_id still belong to the graph.
                GatewayRefundEntry::whereIn('refund_id', $refunds->pluck('id'))
                    ->orderBy('id')->lockForUpdate()->get();
            }
        }
        PaymentReconciliation::where('payment_id', $payment->id)
            ->orderBy('id')->lockForUpdate()->get();

        return ['payment' => $payment, 'refunds' => $refunds->keyBy('id')];
    }

    /**
     * Materialise the original entry for a legacy refund row that
     * predates the ledger (seeded gateway_amount/reference/status
     * with no entries). No-op when entries already exist or the
     * refund never reached the gateway.
     */
    public function ensureOriginalEntry(Refund $refund, string $source = 'legacy'): ?GatewayRefundEntry
    {
        if (!self::tableExists()) {
            return null;
        }
        $existing = GatewayRefundEntry::where('refund_id', $refund->id)
            ->orderBy('id')->first();
        if ($existing) {
            return $existing;
        }
        if ($refund->gateway_refund_reference === null
            && $refund->gateway_amount === null
            && $refund->status !== Refund::STATUS_PROCESSED) {
            return null;
        }
        if ($refund->gateway_refund_reference !== null) {
            $byId = GatewayRefundEntry::where('gateway', $refund->gateway)
                ->where('gateway_entry_id', (string) $refund->gateway_refund_reference)
                ->first();
            if ($byId) {
                // Ownership: an entry belonging to another refund or
                // another payment is never adopted/mutated here; the
                // caller's signal path flags the conflict instead.
                if (($byId->refund_id !== null
                        && (int) $byId->refund_id !== (int) $refund->id)
                    || ($byId->payment_id !== null
                        && (int) $byId->payment_id !== (int) $refund->payment_id)) {
                    return null;
                }
                if ($byId->refund_id === null) {
                    $byId->update([
                        'refund_id' => $refund->id,
                        'payment_id' => $refund->payment_id,
                        'kind' => GatewayRefundEntry::KIND_ORIGINAL,
                    ]);
                }

                return $byId->fresh();
            }
        }

        $status = match (true) {
            $refund->status === Refund::STATUS_PROCESSED
                || $refund->hasProcessedConfirmation() => GatewayRefundEntry::STATUS_PROCESSED,
            $refund->status === Refund::STATUS_FAILED => GatewayRefundEntry::STATUS_FAILED,
            default => GatewayRefundEntry::STATUS_PENDING,
        };
        $amountKobo = $refund->gateway_amount !== null
            ? PaymentService::kobo($refund->gateway_amount)
            : PaymentService::kobo($refund->amount);

        $entry = GatewayRefundEntry::create([
            'refund_id' => $refund->id,
            'payment_id' => $refund->payment_id,
            'gateway' => $refund->gateway,
            'gateway_entry_id' => $refund->gateway_refund_reference !== null
                ? (string) $refund->gateway_refund_reference : null,
            'merchant_note_refund_id' => $refund->id,
            'kind' => GatewayRefundEntry::KIND_ORIGINAL,
            'status' => $status,
            'amount' => PaymentService::naira($amountKobo),
            'max_pending_amount' => PaymentService::naira(
                $status === GatewayRefundEntry::STATUS_PENDING ? $amountKobo : 0
            ),
            'accounted_amount' => PaymentService::naira(
                $refund->status === Refund::STATUS_PROCESSED
                    ? min(PaymentService::kobo($refund->amount), $amountKobo)
                    : 0
            ),
            'source' => $source,
            'resolution' => match ($refund->resolution) {
                'correction_dismissed_with_proof', 'marked_failed_with_proof' => 'dismissed',
                'accepted_gateway_amount', 'manual_confirmed_processed',
                'reconciliation_adjusted' => 'accepted',
                default => null,
            },
            'resolved_at' => $refund->resolution ? now() : null,
            'first_seen_at' => $refund->created_at ?? now(),
            'last_seen_at' => now(),
        ]);
        $this->retainEvidence($entry, $this->evidenceFromSignal([
            'raw' => is_array($refund->gateway_response)
                ? $refund->gateway_response : [],
            'note_refund_id' => $refund->id,
            'entry_id' => $entry->gateway_entry_id,
        ]));

        return $entry->fresh();
    }

    /**
     * Record one gateway signal against its entry, creating the entry
     * if this is its first sighting. Routing: an entry first seen
     * unmatched is attached to the refund a later signal identifies
     * (merchant note / stored reference); an entry already attached
     * to a refund is never silently re-attached elsewhere.
     *
     * @param  array{refund: ?Refund, payment: ?Payment, gateway: string,
     *               entry_id: ?string, note_refund_id: ?int,
     *               outcome: string, amount_kobo: ?int, source: string,
     *               kind: ?string, raw: ?array}  $signal
     * @return array{entry: GatewayRefundEntry, created: bool,
     *               previous_status: ?string, previous_amount_kobo: ?int,
     *               amount_changed: bool, landed: bool,
     *               superseded_resolution: bool, contradicted_processed: bool}
     */
    public function recordSignal(array $signal): array
    {
        $refund = $signal['refund'] ?? null;
        $payment = $signal['payment'] ?? $refund?->payment()->first();
        $gateway = $signal['gateway'];
        $entryId = isset($signal['entry_id']) && $signal['entry_id'] !== null
            && $signal['entry_id'] !== ''
            ? (string) $signal['entry_id'] : null;
        $outcome = match ($signal['outcome']) {
            'processed' => GatewayRefundEntry::STATUS_PROCESSED,
            'failed' => GatewayRefundEntry::STATUS_FAILED,
            default => GatewayRefundEntry::STATUS_PENDING,
        };
        $amountKobo = $signal['amount_kobo'] ?? null;

        // Negative gateway figures are reporting errors, never money
        // movement: reject without mutating any entry. Callers flag
        // the invalid signal for an admin dismiss exit.
        if ($amountKobo !== null && $amountKobo < 0) {
            $existing = $entryId !== null
                ? $this->entryFor($gateway, $entryId) : null;

            return [
                'entry' => $existing,
                'created' => false,
                'previous_status' => $existing?->status,
                'previous_amount_kobo' => $existing?->amountKobo(),
                'amount_changed' => false,
                'landed' => false,
                'superseded_resolution' => false,
                'contradicted_processed' => false,
                'conflict' => false,
                'invalid_amount' => true,
                'status_changed' => false,
            ];
        }

        // A signal naming a refund on a DIFFERENT payment than the
        // signal's own payment is foreign to that refund: route it
        // as unmatched money on the signal payment (note preserved)
        // instead of mutating the foreign refund's ledger.
        if ($refund && $payment
            && (int) $refund->payment_id !== (int) $payment->id) {
            $signal['note_refund_id'] ??= $refund->id;
            $refund = null;
        }

        // No-id unmatched identity EXCLUDES amount: a pending ->
        // processed landing or a processed amount correction is the
        // same gateway entry, never a second reserving/accounting
        // row. Identity is gateway + payment + merchant note + any
        // stable gateway reference (flw_ref / tx_ref / reference
        // that distinguishes this entry from the payment itself).
        // Truly anonymous signals merge deterministically onto a
        // compatible existing no-id entry (see
        // findNoIdUnmatchedCandidate); evidence that distinguishes
        // entries (different stable ref, different note, different
        // gateway creation stamp, or a pending signal on top of a
        // differently-amounted processed entry) keeps duplicates
        // as separate entries.
        $noIdCandidate = null;
        if ($entryId === null && !$refund && $payment) {
            $noIdCandidate = $this->findNoIdUnmatchedCandidate(
                $signal, $payment, $outcome, $amountKobo,
            );
            if ($noIdCandidate && $noIdCandidate->gateway_entry_id !== null) {
                $entryId = (string) $noIdCandidate->gateway_entry_id;
            } else {
                $entryId = $this->syntheticNoIdIdentity($signal, $payment);
                // The base identity may already be taken by an entry
                // the candidate search judged DISTINCT (e.g. a
                // pending duplicate on top of a processed entry):
                // derive a distinct identity instead of colliding
                // with / merging into that entry.
                $taken = GatewayRefundEntry::where('gateway', $gateway)
                    ->where('gateway_entry_id', $entryId)->first();
                if ($taken && (!$noIdCandidate
                        || (int) $taken->id !== (int) $noIdCandidate->id)) {
                    $entryId = 'no-id:' . sha1(json_encode([
                        $entryId, $outcome, $amountKobo ?? 0,
                        GatewayRefundEntry::where('payment_id', $payment->id)
                            ->where('gateway', $gateway)->count(),
                        (int) (GatewayRefundEntry::where('payment_id', $payment->id)
                            ->where('gateway', $gateway)->max('id') ?? 0),
                    ]));
                    $noIdCandidate = null;
                }
            }
        }

        if ($refund) {
            $this->ensureOriginalEntry($refund);
        }

        $entry = null;
        if ($entryId !== null) {
            $entry = GatewayRefundEntry::where('gateway', $gateway)
                ->where('gateway_entry_id', $entryId)
                ->lockForUpdate()->first();
        } elseif ($refund) {
            // No-id signal (manual confirmation / id-less gateway
            // response): it belongs to the refund's original/manual
            // entry, never a second anonymous row. A no-id duplicate
            // signal (original already identified by a gateway id)
            // merges onto the existing no-id duplicate entry so a
            // replay/correction never splits accounting.
            $entry = GatewayRefundEntry::where('refund_id', $refund->id)
                ->whereNull('gateway_entry_id')
                ->whereIn('kind', [
                    GatewayRefundEntry::KIND_ORIGINAL,
                    GatewayRefundEntry::KIND_MANUAL,
                ])
                ->orderBy('id')->lockForUpdate()->first();
            if (!$entry) {
                $entry = $this->findNoIdDuplicateCandidate(
                    $refund, $outcome, $amountKobo,
                );
            }
        }
        $entry ??= $noIdCandidate;

        // Ownership guard on EVERY path, including refund=null
        // unmatched signals: an entry belonging to another payment,
        // or attached to a refund this signal did not identify, is
        // never mutated by a foreign signal. Gateway entry ids are
        // unique, so this is a routing/data anomaly the caller
        // flags as a conflict on the signal's payment (with a
        // dismiss exit) instead of corrupting the owner's entry,
        // stealing its reconciliation record, or stranding the
        // owner blocked with no exit.
        $signalPaymentId = $payment?->id ?? $refund?->payment_id;
        if ($entry && (
            ($entry->payment_id !== null && $signalPaymentId !== null
                && (int) $entry->payment_id !== (int) $signalPaymentId)
            || ($refund && $entry->refund_id !== null
                && (int) $entry->refund_id !== (int) $refund->id)
            || (!$refund && $entry->refund_id !== null
                && empty($signal['allow_attached_unmatched']))
        )) {
            return [
                'entry' => $entry,
                'created' => false,
                'previous_status' => $entry->status,
                'previous_amount_kobo' => $entry->amountKobo(),
                'amount_changed' => false,
                'landed' => false,
                'superseded_resolution' => false,
                'contradicted_processed' => false,
                'conflict' => true,
                'invalid_amount' => false,
                'status_changed' => false,
            ];
        }

        $created = false;
        $previousStatus = $entry?->status;
        $previousAmountKobo = $entry?->amountKobo();
        $supersededResolution = false;
        $contradictedProcessed = false;
        $landed = false;
        // Dismissed pending entry re-seen at or below the maximum
        // pending figure the admin dismissed: no new money beyond
        // the proof, so the dismissal stands, the entry figure does
        // not shrink, and nothing re-flags/reserves. Growth above
        // the dismissed maximum (or landing processed) supersedes.
        $dismissedPendingLower = $entry !== null
            && $entry->isDismissed()
            && $previousStatus === GatewayRefundEntry::STATUS_PENDING
            && $outcome === GatewayRefundEntry::STATUS_PENDING
            && $amountKobo !== null
            && $amountKobo <= $entry->maxPendingKobo();

        if (!$entry) {
            $kind = $signal['kind'] ?? $this->inferKind($refund, $entryId);
            $entry = GatewayRefundEntry::create([
                'refund_id' => $refund?->id,
                'payment_id' => $payment?->id ?? $refund?->payment_id,
                'gateway' => $gateway,
                'gateway_entry_id' => $entryId,
                'merchant_note_refund_id' => $signal['note_refund_id'] ?? $refund?->id,
                'kind' => $kind,
                'status' => $outcome,
                'amount' => PaymentService::naira($amountKobo ?? 0),
                'max_pending_amount' => PaymentService::naira(
                    $outcome === GatewayRefundEntry::STATUS_PENDING
                        ? ($amountKobo ?? 0) : 0
                ),
                'accounted_amount' => '0.00',
                'source' => $signal['source'] ?? 'webhook',
                'payload' => $signal['raw'] ?? null,
                'first_seen_at' => now(),
                'last_seen_at' => now(),
            ]);
            $this->retainEvidence($entry, $this->evidenceFromSignal(
                array_merge($signal, ['entry_id' => $entryId]), $payment,
            ));
            $entry->refresh();
            $created = true;
            $landed = $outcome === GatewayRefundEntry::STATUS_PROCESSED;
        } else {
            $updates = [
                'last_seen_at' => now(),
                'source' => $signal['source'] ?? $entry->source,
            ];
            if (!empty($signal['raw']) && !$dismissedPendingLower) {
                $updates['payload'] = $signal['raw'];
            }
            if (($signal['note_refund_id'] ?? null) !== null
                && !$dismissedPendingLower) {
                $updates['merchant_note_refund_id'] = $signal['note_refund_id'];
            }
            // Route a previously unmatched entry to its refund.
            if ($entry->refund_id === null && $refund) {
                $updates['refund_id'] = $refund->id;
                $updates['payment_id'] = $refund->payment_id;
                $updates['kind'] = $signal['kind']
                    ?? $this->inferKind($refund, $entryId, $entry->id);
            }
            // Unknown -> known payment transition: adopt the now
            // identified payment so the entry reserves/blocks (and
            // is adjustable) on the correct payment.
            if ($entry->payment_id === null && $signalPaymentId !== null) {
                $updates['payment_id'] = $signalPaymentId;
            }
            // A legacy anonymous entry merged by candidate search
            // gains the synthetic identity so records can address it.
            if ($entry->gateway_entry_id === null && $entryId !== null
                && !$refund) {
                $updates['gateway_entry_id'] = $entryId;
            }

            if ($dismissedPendingLower) {
                // Proof stands (see above): last-seen only.
            } elseif ($entry->status === GatewayRefundEntry::STATUS_PROCESSED
                && $outcome !== GatewayRefundEntry::STATUS_PROCESSED) {
                // Money has left: a late pending/failed signal for
                // the same entry never downgrades it.
                $contradictedProcessed = true;
            } else {
                $landed = $outcome === GatewayRefundEntry::STATUS_PROCESSED
                    && $previousStatus !== GatewayRefundEntry::STATUS_PROCESSED;
                $updates['status'] = $outcome;
                if ($amountKobo !== null) {
                    $updates['amount'] = PaymentService::naira($amountKobo);
                    if ($outcome === GatewayRefundEntry::STATUS_PENDING) {
                        $updates['max_pending_amount'] = PaymentService::naira(max(
                            $entry->maxPendingKobo(),
                            $amountKobo,
                        ));
                    }
                }
                // Any amount or status change on a resolved entry
                // supersedes the resolution: a dismissed pending
                // duplicate growing 10k -> 40k, a dismissed entry
                // landing processed, a failed entry reviving to
                // pending — the discrepancy is live again and
                // re-reserves at the new maximum. A same-amount,
                // same-status replay never supersedes a dismissal
                // (proof stands until the gateway truth changes).
                $amountChanged = $amountKobo !== null
                    && $previousAmountKobo !== null
                    && $amountKobo !== $previousAmountKobo;
                $statusChanged = $previousStatus !== null
                    && $outcome !== $previousStatus;
                if ($entry->resolution !== null
                    && ($landed || $amountChanged || $statusChanged
                        || !empty($signal['force_supersede_resolution'])
                        // Processed signal superseding an admin
                        // mark-failed (refund in failed state): the
                        // dismissal is superseded even at the same
                        // amount — money left after all.
                        || ($outcome === GatewayRefundEntry::STATUS_PROCESSED
                            && $refund
                            && $refund->status === Refund::STATUS_FAILED)
                        // An accepted entry whose accounted part
                        // never matched its figure was never truly
                        // accounted; a processed reassertion re-flags
                        // it instead of stranding the difference.
                        || ($entry->resolution === 'accepted'
                            && $outcome === GatewayRefundEntry::STATUS_PROCESSED
                            && $amountKobo !== null
                            && $entry->accountedKobo() !== $amountKobo))) {
                    $updates['resolution'] = null;
                    $updates['resolved_at'] = null;
                    $supersededResolution = true;
                }
            }
            $entry->update($updates);
            $entry->refresh();
            // Identity evidence is retained as a union: the payload
            // above only holds this latest sighting, and a later
            // replay carrying only first-seen evidence must still
            // match this entry instead of splitting it.
            $this->retainEvidence($entry, $this->evidenceFromSignal(
                array_merge($signal, ['entry_id' => $entryId]), $payment,
            ));
            $entry->refresh();
        }

        return [
            'entry' => $entry,
            'created' => $created,
            'previous_status' => $previousStatus,
            'previous_amount_kobo' => $previousAmountKobo,
            'amount_changed' => $amountKobo !== null
                && $previousAmountKobo !== null
                && $amountKobo !== $previousAmountKobo
                && !$contradictedProcessed
                && !$dismissedPendingLower,
            'landed' => $landed,
            'superseded_resolution' => $supersededResolution,
            'contradicted_processed' => $contradictedProcessed,
            'conflict' => false,
            'invalid_amount' => false,
            'status_changed' => $previousStatus !== null
                && $entry->status !== $previousStatus,
        ];
    }

    /**
     * Stable gateway reference distinguishing one no-id entry from
     * another (flw_ref / reference / tx_ref / transaction
     * reference), or null when the only reference present is the
     * payment's own reference, which every refund on the payment
     * shares and therefore distinguishes nothing.
     */
    public function stableRefFromRaw(array $raw, ?Payment $payment = null, ?string $paymentReference = null): ?string
    {
        $ref = $raw['flw_ref'] ?? $raw['refund_reference']
            ?? $raw['reference'] ?? $raw['tx_ref']
            ?? ($raw['transaction']['reference'] ?? null)
            ?? ($raw['data']['flw_ref'] ?? null);
        if (!is_scalar($ref) || (string) $ref === '') {
            return null;
        }
        $ref = (string) $ref;
        if ($payment !== null && $payment->gateway_reference !== null
            && $ref === (string) $payment->gateway_reference) {
            return null;
        }
        if ($paymentReference !== null && $ref === $paymentReference
            && !isset($raw['flw_ref'])) {
            return null;
        }

        return $ref;
    }

    /**
     * Normalized merchant-note text distinguishing one no-id entry
     * from another ("Dashboard refund alpha" vs "... beta"), or
     * null when absent. Only used as identity evidence when no
     * stable gateway reference identifies the entry: a stable ref
     * beats note/stamp variance on the same entry.
     */
    public function merchantNoteText(array $raw): ?string
    {
        $note = $raw['merchant_note'] ?? $raw['note'] ?? null;
        if (!is_string($note) || trim($note) === '') {
            return null;
        }

        return mb_strtolower(preg_replace('/\s+/', ' ', trim($note)));
    }

    /**
     * Merchant-note text specific enough to be strong identity
     * evidence, or null for a generic note ("Dashboard refund",
     * "parent request", ...) that every refund on the payment may
     * share. A generic note overlap never proves identity and never
     * overrides a differing stable reference or specific note.
     */
    public function strongNoteText(array $raw): ?string
    {
        $note = $this->merchantNoteText($raw);
        if ($note === null || preg_match('/^refund #\d+\b/', $note)) {
            return null;
        }
        $generic = [
            'dashboard', 'refund', 'refunds', 'parent', 'request',
            'requested', 'processed', 'processing', 'payment',
            'payments', 'school', 'fee', 'fees', 'manual', 'gateway',
            'reversal', 'reversed', 'duplicate', 'partial', 'full',
            'money', 'back', 'customer', 'transaction', 'charge',
            'credit', 'debit', 'payout', 'settlement', 'admin',
            'office', 'bank', 'transfer', 'online', 'the', 'a', 'an',
            'for', 'of', 'to', 'via', 'from', 'by', 'and', 'or', 'id',
            'reference', 'ref', 'confirmation', 'confirmed',
            'approved', 'approval', 'return', 'returned',
            'reimbursement', 'adjustment', 'reconciliation',
            'unclaimed', 'possible', 'same', 'separate', 'distinct',
            'confirmation', 'processed', 'successful', 'success',
            'completed', 'complete', 'pending', 'failed',
        ];
        $tokens = preg_split('/[^a-z0-9]+/', $note, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($tokens as $token) {
            if (is_numeric($token) || !in_array($token, $generic, true)) {
                return $note;
            }
        }

        return null;
    }

    /**
     * Creation instant only when the stamp is precise to the second
     * (epoch, or a date-time carrying seconds). A date-only or
     * truncated (hour/minute) stamp names a whole day/minute every
     * refund that day shares, so it is NOT strong evidence and is
     * dropped rather than widening an identity collision.
     */
    public function preciseCreatedInstant(array $raw): ?int
    {
        $stamp = $this->rawCreatedStamp($raw);
        if ($stamp === null) {
            return null;
        }
        if (!is_numeric($stamp)
            && !preg_match('/\d{1,2}:\d{2}:\d{2}/', trim($stamp))) {
            return null;
        }

        return $this->createdInstant($raw);
    }

    /**
     * Gateway creation stamp parsed to an instant (epoch seconds),
     * format-insensitive: ISO-8601 with Z or offset, naive
     * "Y-m-d H:i:s" (read as UTC, consistently), and epoch
     * seconds/milliseconds all compare by the instant they name,
     * never by their string form. Null when absent/unparseable.
     */
    public function createdInstant(array $raw): ?int
    {
        $stamp = $this->rawCreatedStamp($raw);
        if ($stamp === null) {
            return null;
        }
        if (is_numeric($stamp)) {
            $value = (int) $stamp;

            // Milliseconds since epoch vs seconds.
            return $value > 100000000000 ? intdiv($value, 1000) : $value;
        }
        $parsed = strtotime($stamp . (preg_match(
            '/(z|[+-]\d{2}:?\d{2})$/i', trim($stamp),
        ) ? '' : ' UTC'));

        return $parsed === false ? null : $parsed;
    }

    /**
     * Identity evidence carried by one signal: every value that can
     * distinguish this gateway entry from another on the same
     * payment. Strong evidence (stable ref, note text, creation
     * instant) identifies an entry; the merchant-note refund id is
     * weak (an original and its duplicate share it).
     *
     * @return array{stable_refs: array, note_texts: array,
     *               created_instants: array, note_refund_ids: array,
     *               gateway_entry_ids: array, proof_references: array,
     *               pairs: array}
     */
    public function evidenceFromSignal(array $signal, ?Payment $payment = null): array
    {
        $raw = is_array($signal['raw'] ?? null) ? $signal['raw'] : [];
        $evidence = self::emptyEvidence();
        $stableRef = $this->stableRefFromRaw(
            $raw, $payment, $signal['payment_reference'] ?? null,
        );
        if ($stableRef !== null) {
            $evidence['stable_refs'][] = $stableRef;
        }
        // Only a specific note is strong evidence: "Refund #<id>:"
        // is the note-id channel, and a generic note ("Dashboard
        // refund") is shared by distinct money.
        $noteText = $this->strongNoteText($raw);
        if ($noteText !== null) {
            $evidence['note_texts'][] = $noteText;
        }
        // Only a second-precise stamp is strong evidence; a
        // date-only/truncated stamp is dropped (see above).
        $instant = $this->preciseCreatedInstant($raw);
        if ($instant !== null) {
            $evidence['created_instants'][] = $instant;
        }
        $noteId = $signal['note_refund_id'] ?? null;
        if ($noteId === null && isset($raw['merchant_note'])
            && is_string($raw['merchant_note'])
            && preg_match('/Refund #(\d+)/', $raw['merchant_note'], $m)) {
            $noteId = (int) $m[1];
        }
        if ($noteId !== null) {
            $evidence['note_refund_ids'][] = (int) $noteId;
        }
        if (!empty($signal['entry_id'])) {
            $evidence['gateway_entry_ids'][] = (string) $signal['entry_id'];
        }
        if (!empty($raw['proof_reference']) && is_scalar($raw['proof_reference'])) {
            $evidence['proof_references'][] = (string) $raw['proof_reference'];
        }
        // Pair-aware retention: the strong values THIS sighting
        // carried together. The union lists alone cannot tell
        // alpha@T1 + beta@T2 (two sightings) from alpha@T2 (a
        // cross-pair combination never seen together, which may be
        // distinct money and must flag, never silently merge).
        if ($stableRef !== null || $noteText !== null || $instant !== null) {
            $evidence['pairs'][] = [
                'stable_ref' => $stableRef,
                'note_text' => $noteText,
                'created_instant' => $instant,
            ];
        }

        return $evidence;
    }

    public static function emptyEvidence(): array
    {
        return [
            'stable_refs' => [], 'note_texts' => [],
            'created_instants' => [], 'note_refund_ids' => [],
            'gateway_entry_ids' => [], 'proof_references' => [],
            'pairs' => [],
        ];
    }

    /** Union of evidence sets (first-seen values are never lost). */
    public static function mergeEvidence(array ...$sets): array
    {
        $merged = self::emptyEvidence();
        foreach ($sets as $set) {
            foreach ($merged as $key => $values) {
                foreach ((array) ($set[$key] ?? []) as $value) {
                    if (!in_array($value, $merged[$key], true)) {
                        $merged[$key][] = $value;
                    }
                }
            }
        }

        return $merged;
    }

    /**
     * Every identity-evidence value ever seen for an entry: the
     * persisted retained set, plus whatever the latest payload and
     * the entry's own columns still carry (pre-migration rows).
     */
    public function retainedEvidence(GatewayRefundEntry $entry): array
    {
        $stored = self::hasIdentityEvidenceColumn()
            && is_array($entry->identity_evidence)
            ? $entry->identity_evidence : [];
        $fromPayload = $this->evidenceFromSignal([
            'raw' => is_array($entry->payload) ? $entry->payload : [],
            'note_refund_id' => $entry->merchant_note_refund_id,
            'entry_id' => $entry->gateway_entry_id,
        ], $entry->payment_id
            ? Payment::find($entry->payment_id) : null);

        return self::mergeEvidence($stored, $fromPayload);
    }

    /** Persist the union of retained + newly seen evidence. */
    public function retainEvidence(GatewayRefundEntry $entry, array $evidence): void
    {
        if (!self::hasIdentityEvidenceColumn()) {
            return;
        }
        $merged = self::mergeEvidence($this->retainedEvidence($entry), $evidence);
        if ($merged !== self::mergeEvidence(
            is_array($entry->identity_evidence) ? $entry->identity_evidence : [],
        )) {
            $entry->update(['identity_evidence' => $merged]);
            $entry->refresh();
        }
    }

    /**
     * Adopt a gateway identity onto a weak-identity entry (possible-
     * duplicate merge / delta adjust): the real gateway id replaces
     * a null/synthetic id, evidence unions, and future replays route
     * by id. Refuses when another entry already owns the id.
     */
    public function adoptGatewayIdentity(
        GatewayRefundEntry $entry,
        ?string $gatewayEntryId,
        array $evidence,
    ): bool {
        if ($gatewayEntryId !== null && $gatewayEntryId !== ''
            && (string) $entry->gateway_entry_id !== $gatewayEntryId) {
            $owner = $this->entryFor($entry->gateway, $gatewayEntryId);
            if ($owner && (int) $owner->id !== (int) $entry->id) {
                return false;
            }
            $evidence = self::mergeEvidence($evidence, [
                'gateway_entry_ids' => array_filter([
                    $entry->gateway_entry_id, $gatewayEntryId,
                ]),
            ]);
            $entry->update(['gateway_entry_id' => $gatewayEntryId]);
            $entry->refresh();
        }
        $this->retainEvidence($entry, $evidence);

        return true;
    }

    /**
     * Strong-evidence overlap score between a signal's evidence and
     * an entry's retained evidence: stable ref beats specific note
     * beats precise instant. Generic notes and date-only stamps
     * never reach the evidence set, so they score nothing.
     */
    public function evidenceOverlapScore(array $signalEvidence, array $retained): int
    {
        $score = 0;
        foreach (['stable_refs' => 100, 'note_texts' => 60,
            'created_instants' => 40] as $key => $weight) {
            if (array_intersect(
                (array) ($signalEvidence[$key] ?? []),
                (array) ($retained[$key] ?? []),
            ) !== []) {
                $score += $weight;
            }
        }

        return $score;
    }

    /**
     * Pair-aware identity check for a signal carrying BOTH a
     * specific note and a precise instant: true only when one
     * retained sighting carried that exact note+instant together.
     * False when each value appears in the retained union but no
     * sighting paired them (cross-pair: alpha@T1 + beta@T2 retained,
     * alpha@T2 signalled — possibly distinct money), and false for
     * legacy retained sets with no pairs (unproven pairs flag
     * rather than silently merge). Null when the signal lacks a
     * note or an instant, so the pair rule does not apply.
     */
    public function evidencePairSeenTogether(array $signalEvidence, array $retained): ?bool
    {
        $notes = (array) ($signalEvidence['note_texts'] ?? []);
        $instants = (array) ($signalEvidence['created_instants'] ?? []);
        if ($notes === [] || $instants === []) {
            return null;
        }
        foreach ((array) ($retained['pairs'] ?? []) as $pair) {
            if (is_array($pair)
                && in_array($pair['note_text'] ?? null, $notes, true)
                && in_array($pair['created_instant'] ?? null, $instants, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Suspect score: strong-evidence overlap REWARDED, distinguishing
     * evidence PENALIZED at the same weight (both sides carry a
     * channel and no retained value matches — a differing stable ref
     * is an identity-grade contradiction, not a detail a note+instant
     * overlap can outvote), and a cross-pair note+instant (each in
     * the union, never seen together) penalized further. Reward-only
     * scoring could pick a contradicted entry as the suspect and
     * present a negative delta whose adjust would cut accounted
     * money wrongly; penalized scoring prefers the entry the signal
     * does not contradict.
     */
    public function evidenceScore(array $signalEvidence, array $retained): int
    {
        $score = 0;
        foreach (['stable_refs' => 100, 'note_texts' => 60,
            'created_instants' => 40] as $key => $weight) {
            $signalValues = (array) ($signalEvidence[$key] ?? []);
            $retainedValues = (array) ($retained[$key] ?? []);
            if ($signalValues === [] || $retainedValues === []) {
                continue;
            }
            $score += array_intersect($signalValues, $retainedValues) !== []
                ? $weight : -$weight;
        }
        if ($this->evidencePairSeenTogether($signalEvidence, $retained) === false
            && array_intersect(
                (array) ($signalEvidence['note_texts'] ?? []),
                (array) ($retained['note_texts'] ?? []),
            ) !== []
            && array_intersect(
                (array) ($signalEvidence['created_instants'] ?? []),
                (array) ($retained['created_instants'] ?? []),
            ) !== []) {
            $score -= 50;
        }

        return $score;
    }

    /**
     * Accounted entry a new gateway signal may merely be
     * re-reporting: money already in accounting under a manual /
     * no-id / synthetic identity, so a signal carrying a real
     * gateway id (or distinguishing evidence) cannot be assumed to
     * be new money. With $includeStrongIdentity (a no-id signal
     * after an id-accounted entry — the symmetric direction) real
     * gateway-id entries are suspects too. Suspect selection
     * prefers the penalized evidence score (overlap rewarded,
     * distinguishing/cross-pair evidence penalized — see
     * evidenceScore) over an exact accounted amount; otherwise the
     * most recently accounted entry is the suspect the admin
     * adjudicates (delta/merge vs distinct), so the presented
     * delta is computed against the entry the signal least
     * contradicts and never cuts accounted money on a contradicted
     * suspect.
     */
    public function findPossibleDuplicateCandidate(
        string $gateway,
        Payment $payment,
        ?int $amountKobo,
        ?array $signalEvidence = null,
        bool $includeStrongIdentity = false,
    ): ?GatewayRefundEntry {
        if (!self::tableExists()) {
            return null;
        }
        $candidates = GatewayRefundEntry::where('gateway', $gateway)
            ->where('payment_id', $payment->id)
            ->where('status', GatewayRefundEntry::STATUS_PROCESSED)
            ->where('accounted_amount', '>', 0)
            ->where(fn ($q) => $q->whereNull('resolution')
                ->orWhere('resolution', '!=', 'dismissed'))
            ->when(!$includeStrongIdentity, fn ($q) => $q->where(
                fn ($inner) => $inner->whereNull('gateway_entry_id')
                    ->orWhere('gateway_entry_id', 'like', 'no-id:%')
                    ->orWhere('kind', GatewayRefundEntry::KIND_MANUAL),
            ))
            ->orderBy('id')->lockForUpdate()->get();
        if ($candidates->isEmpty()) {
            return null;
        }
        $best = null;
        // Penalized scores can be deeply negative; a suspect must
        // still be returned so the signal flags instead of minting
        // a second full-amount entry.
        $bestScore = PHP_INT_MIN;
        foreach ($candidates as $candidate) {
            $score = $signalEvidence !== null
                ? $this->evidenceScore(
                    $signalEvidence, $this->retainedEvidence($candidate),
                ) : 0;
            if ($amountKobo !== null
                && $candidate->accountedKobo() === $amountKobo) {
                $score += 10;
            }
            // Later entries win ties (most recently accounted).
            if ($score >= $bestScore) {
                $bestScore = $score;
                $best = $candidate;
            }
        }

        return $best;
    }

    private function syntheticNoIdIdentity(array $signal, Payment $payment): string
    {
        $raw = is_array($signal['raw'] ?? null) ? $signal['raw'] : [];
        $stableRef = $this->stableRefFromRaw(
            $raw, $payment, $signal['payment_reference'] ?? null,
        );

        return 'no-id:' . sha1(json_encode([
            $signal['gateway'],
            (int) $payment->id,
            $signal['note_refund_id'] ?? null,
            $stableRef,
            // Distinct note text is distinct money when no stable
            // reference identifies the entry.
            $stableRef === null ? $this->merchantNoteText($raw) : null,
        ]));
    }

    /**
     * Retained-identity lookup for a no-id signal: an entry first
     * seen unmatched, since adjusted/accepted into accounting (now
     * attached to its adjustment/owner refund), keeps its synthetic
     * identity. An identical replay matches it (no second entry or
     * record); a correction routes to its owner refund as a
     * delta-only discrepancy. Returns that attached entry, or null
     * when the signal is genuinely unmatched/distinct. Callers must
     * hold the payment graph lock (routing recheck under lock).
     */
    public function findRetainedNoIdEntry(
        array $signal,
        Payment $payment,
        string $outcome,
        ?int $amountKobo,
    ): ?GatewayRefundEntry {
        $candidate = $this->findNoIdUnmatchedCandidate(
            $signal, $payment, $outcome, $amountKobo,
        );

        return $candidate !== null && $candidate->refund_id !== null
            ? $candidate : null;
    }

    /** Any compatible no-id merge target (unmatched or retained). */
    public function findNoIdCandidate(
        array $signal,
        Payment $payment,
        string $outcome,
        ?int $amountKobo,
    ): ?GatewayRefundEntry {
        return $this->findNoIdUnmatchedCandidate(
            $signal, $payment, $outcome, $amountKobo,
        );
    }

    /**
     * Deterministic merge target for a truly anonymous unmatched
     * signal. Compatible candidates are existing no-id unmatched
     * entries on the same payment/gateway whose note and stable
     * reference do not distinguish them from this signal. Among
     * compatible candidates a pending entry (landing/correction)
     * beats a failed entry (revival), which beats a processed entry
     * (correction/replay); an exact amount match breaks ties within
     * a status. A pending signal on top of a differently-amounted
     * processed entry is a distinct pending duplicate, never merged
     * into (and hidden inside) the processed entry.
     */
    private function findNoIdUnmatchedCandidate(
        array $signal,
        Payment $payment,
        string $outcome,
        ?int $amountKobo,
    ): ?GatewayRefundEntry {
        if (!self::tableExists()) {
            return null;
        }
        $signalEvidence = $this->evidenceFromSignal($signal, $payment);
        $noteId = $signal['note_refund_id'] ?? null;

        $candidates = GatewayRefundEntry::where('gateway', $signal['gateway'])
            ->where('payment_id', $payment->id)
            ->where(function ($q) {
                // Still-unmatched no-id entries, plus retained
                // identity: a weak-identity entry (synthetic no-id,
                // null-id manual/original) since adjusted/accepted
                // into accounting keeps its identity so a replay or
                // correction matches it instead of minting a second
                // entry that double-accounts. A settled entry with a
                // real gateway id is NOT a candidate: a no-id signal
                // next to it may be distinct duplicate money.
                $q->where(fn ($inner) => $inner->whereNull('refund_id')
                    ->where('kind', GatewayRefundEntry::KIND_UNMATCHED)
                    ->where(fn ($id) => $id->whereNull('gateway_entry_id')
                        ->orWhere('gateway_entry_id', 'like', 'no-id:%')))
                    ->orWhere(fn ($inner) => $inner
                        ->where(fn ($id) => $id->whereNull('gateway_entry_id')
                            ->orWhere('gateway_entry_id', 'like', 'no-id:%')
                            ->orWhere('kind', GatewayRefundEntry::KIND_MANUAL))
                        ->where(fn ($acc) => $acc
                            ->where('accounted_amount', '>', 0)
                            ->orWhere('resolution', 'accepted')));
            })
            ->orderBy('id')->lockForUpdate()->get();

        $best = null;
        $bestScore = -1;
        foreach ($candidates as $candidate) {
            $retained = $this->retainedEvidence($candidate);
            $overlap = [];
            $distinguishes = false;
            foreach (['stable_refs', 'note_texts', 'created_instants'] as $key) {
                $signalValues = $signalEvidence[$key];
                $retainedValues = $retained[$key];
                if ($signalValues !== [] && $retainedValues !== []) {
                    if (array_intersect($signalValues, $retainedValues) !== []) {
                        $overlap[] = $key;
                    } else {
                        // Both sides carry this evidence type and no
                        // retained value matches: distinguishing.
                        $distinguishes = true;
                    }
                }
            }
            $noteIdDistinguishes = $noteId !== null
                && $overlap === []
                && (($retained['note_refund_ids'] !== []
                        && !in_array((int) $noteId, $retained['note_refund_ids'], true)
                        && $candidate->merchant_note_refund_id !== null
                        && (int) $candidate->merchant_note_refund_id !== (int) $noteId)
                    // A signal naming a different refund than the
                    // adjusted entry's owner is that refund's money,
                    // never silently rerouted onto this entry.
                    || ($candidate->refund_id !== null
                        && (int) $candidate->refund_id !== (int) $noteId));
            $isAdjusted = $candidate->accountedKobo() > 0
                || $candidate->resolution === 'accepted';
            // A single retained-evidence overlap never overrides
            // distinguishing evidence in another channel: same
            // instant with a differing note, same note with a
            // differing instant, and any overlap at all against a
            // differing stable ref are distinct-money suspects the
            // caller flags as a possible duplicate, never a silent
            // merge. The retained union therefore cannot widen the
            // collision. Only a stable-ref overlap (identity-grade)
            // beats note/stamp variance, and an overlap with no
            // distinguishing channel still matches an adjusted
            // entry (evidence appearing/disappearing, reformatted
            // instants, first-seen retained values).
            // Pair-aware: a note+instant signal whose values each
            // appear in the union but were never seen together
            // (alpha@T1 + beta@T2 retained, alpha@T2 signalled) is
            // a cross-pair distinct-money suspect — it flags as a
            // possible duplicate, never silently merges, whether
            // the candidate is adjusted or still unmatched. A
            // stable-ref overlap still proves identity (the ref is
            // the entry, note/stamp variance notwithstanding).
            $pairSeen = $this->evidencePairSeenTogether($signalEvidence, $retained);
            $crossPair = $pairSeen === false
                && in_array('note_texts', $overlap, true)
                && in_array('created_instants', $overlap, true)
                && !in_array('stable_refs', $overlap, true);
            $identityProven = in_array('stable_refs', $overlap, true)
                || ($overlap !== [] && !$distinguishes && $isAdjusted
                    && $pairSeen !== false);
            if ($crossPair
                || (!$identityProven && ($distinguishes || $noteIdDistinguishes))) {
                continue;
            }
            $score = $this->noIdTransitionScore(
                $candidate, $outcome, $amountKobo,
            );
            if ($score === null) {
                continue;
            }
            $score += 40 * count($overlap);
            if ($noteId !== null
                && in_array((int) $noteId, $retained['note_refund_ids'], true)) {
                $score += 20;
            }
            // Retained adjusted identity at the exact accounted
            // figure beats a merely compatible pending entry: an
            // identical replay is that entry, not a landing of
            // another anonymous pending duplicate.
            if ($candidate->refund_id !== null && $amountKobo !== null
                && $amountKobo === $candidate->amountKobo()
                && $candidate->accountedKobo() === $amountKobo) {
                $score += 30;
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $candidate;
            }
        }

        return $best;
    }

    private function findNoIdDuplicateCandidate(
        Refund $refund,
        string $outcome,
        ?int $amountKobo,
    ): ?GatewayRefundEntry {
        $candidates = GatewayRefundEntry::where('refund_id', $refund->id)
            ->whereNull('gateway_entry_id')
            ->where('kind', GatewayRefundEntry::KIND_DUPLICATE)
            ->orderBy('id')->lockForUpdate()->get();
        $best = null;
        $bestScore = -1;
        foreach ($candidates as $candidate) {
            $score = $this->noIdTransitionScore($candidate, $outcome, $amountKobo);
            if ($score !== null && $score > $bestScore) {
                $bestScore = $score;
                $best = $candidate;
            }
        }

        return $best;
    }

    /** Merge score for a no-id signal onto an existing entry, null = distinct. */
    private function noIdTransitionScore(
        GatewayRefundEntry $candidate,
        string $outcome,
        ?int $amountKobo,
    ): ?int {
        $amountMatches = $amountKobo !== null
            && $amountKobo === $candidate->amountKobo();

        return match ($candidate->status) {
            GatewayRefundEntry::STATUS_PENDING => $amountMatches ? 50 : 40,
            GatewayRefundEntry::STATUS_FAILED => $amountMatches ? 30 : 25,
            GatewayRefundEntry::STATUS_PROCESSED => match (true) {
                $outcome === GatewayRefundEntry::STATUS_PROCESSED
                    => $amountMatches ? 20 : 10,
                $outcome === GatewayRefundEntry::STATUS_FAILED => 15,
                // Pending on top of processed: same amount is a
                // contradicted replay of the same entry; a
                // different amount is a distinct pending duplicate.
                default => $amountMatches ? 15 : null,
            },
            default => null,
        };
    }

    private function rawCreatedStamp(array $raw): ?string
    {
        foreach (['created_at', 'created', 'createdAt', 'date_created'] as $key) {
            if (isset($raw[$key]) && is_scalar($raw[$key])
                && (string) $raw[$key] !== '') {
                return (string) $raw[$key];
            }
        }

        return null;
    }

    private function inferKind(?Refund $refund, ?string $entryId, ?int $excludeEntryId = null): string
    {
        if (!$refund) {
            return GatewayRefundEntry::KIND_UNMATCHED;
        }
        if ($entryId !== null && $refund->gateway_refund_reference !== null
            && (string) $refund->gateway_refund_reference === $entryId) {
            return GatewayRefundEntry::KIND_ORIGINAL;
        }
        $hasActiveOriginal = GatewayRefundEntry::where('refund_id', $refund->id)
            ->whereIn('kind', [
                GatewayRefundEntry::KIND_ORIGINAL,
                GatewayRefundEntry::KIND_MANUAL,
            ])
            ->where('status', '!=', GatewayRefundEntry::STATUS_FAILED)
            ->where(fn ($q) => $q->whereNull('resolution')
                ->orWhere('resolution', '!=', 'dismissed'))
            ->when($excludeEntryId, fn ($q) => $q->whereKeyNot($excludeEntryId))
            ->exists();
        // No live original entry (first attempt, or a retry after a
        // failed/dismissed attempt): this entry is the original.
        if (!$hasActiveOriginal
            && in_array($refund->status, [
                Refund::STATUS_APPROVED, Refund::STATUS_PROCESSING,
            ], true)) {
            return GatewayRefundEntry::KIND_ORIGINAL;
        }
        if (!$hasActiveOriginal && $refund->status !== Refund::STATUS_PROCESSED
            && !GatewayRefundEntry::where('refund_id', $refund->id)
                ->when($excludeEntryId, fn ($q) => $q->whereKeyNot($excludeEntryId))
                ->exists()) {
            return GatewayRefundEntry::KIND_ORIGINAL;
        }

        return GatewayRefundEntry::KIND_DUPLICATE;
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, GatewayRefundEntry> */
    public function entriesFor(Refund $refund)
    {
        if (!self::tableExists()) {
            return collect();
        }

        $query = GatewayRefundEntry::where('refund_id', $refund->id)
            ->orderBy('id');
        // Inside a money unit, entry reads lock in id order (the
        // documented graph order) so totals/allocations never race
        // a concurrent signal mutating the same entries.
        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    /**
     * Ledger sums for a refund, in kobo.
     *
     * @return array{processed: int, pending_reserved: int, accounted: int,
     *               reserved: int, original_processed: bool,
     *               has_pending_duplicate: bool, entries: mixed}
     */
    public function totals(Refund $refund): array
    {
        $entries = $this->entriesFor($refund);
        $processed = 0;
        $pendingReserved = 0;
        $accounted = 0;
        $reserved = 0;
        $originalProcessed = false;
        $hasPendingDuplicate = false;

        foreach ($entries as $entry) {
            $accounted += $entry->accountedKobo();
            $reserved += $entry->reservedKobo();
            if ($entry->status === GatewayRefundEntry::STATUS_PROCESSED) {
                // Dismissed entries contribute only their accounted
                // part to every total (accept, correction, presenter).
                $processed += $entry->effectiveProcessedKobo();
                if ($entry->isOriginal()
                    && (!$entry->isDismissed() || $entry->accountedKobo() > 0)) {
                    $originalProcessed = true;
                }
            } elseif ($entry->status === GatewayRefundEntry::STATUS_PENDING
                && $entry->resolution !== 'dismissed') {
                $pendingReserved += $entry->maxPendingKobo();
                if (!$entry->isOriginal()) {
                    $hasPendingDuplicate = true;
                }
            }
        }

        return [
            'processed' => $processed,
            'pending_reserved' => $pendingReserved,
            'accounted' => $accounted,
            'reserved' => $reserved,
            'original_processed' => $originalProcessed,
            'has_pending_duplicate' => $hasPendingDuplicate,
            'entries' => $entries,
        ];
    }

    /**
     * Kobo a refund reserves against its payment, from the ledger:
     * once the original entry has processed, the larger of the
     * accounted/requested amount and total entry reservation (a
     * downward correction still reserves the accounted figure until
     * resolved; a pending duplicate reserves on top of the processed
     * total). Before that, the requested amount (or the larger
     * pending-max original figure) plus every non-original entry's
     * reservation — a duplicate never hides inside the request.
     */
    public function refundReservedKobo(Refund $refund): int
    {
        $totals = $this->totals($refund);
        if ($totals['entries']->isEmpty()) {
            return $refund->effectiveReservedKobo();
        }
        $amountKobo = PaymentService::kobo($refund->amount);

        if ($totals['original_processed']
            || $refund->status === Refund::STATUS_PROCESSED) {
            return max($amountKobo, $totals['reserved'], $totals['accounted']);
        }

        $originalPending = 0;
        $nonOriginalReserved = 0;
        foreach ($totals['entries'] as $entry) {
            if ($entry->isOriginal()) {
                if ($entry->status === GatewayRefundEntry::STATUS_PENDING) {
                    $originalPending = max($originalPending, $entry->reservedKobo());
                }
            } else {
                // Only the unaccounted part reserves on top of the
                // refund amount floor: a dismissed duplicate's
                // accounted part is already inside that floor.
                $nonOriginalReserved += max(
                    0,
                    $entry->reservedKobo() - $entry->accountedKobo(),
                );
            }
        }

        return max($amountKobo, $originalPending) + $nonOriginalReserved;
    }

    /**
     * Total kobo reserved against a payment: every refund's ledger
     * reservation plus unmatched entries and entries attached to
     * non-reserving refunds (requested/rejected/failed), whose money
     * may still leave and must not be re-claimed.
     */
    public function paymentReservedKobo(Payment $payment, ?int $excludeRefundId = null): int
    {
        $reserved = (int) Refund::reservedForPayment($payment->id)
            ->when($excludeRefundId, fn ($q) => $q->whereKeyNot($excludeRefundId))
            ->get()
            ->sum(fn (Refund $refund) => $refund->effectiveReservedKobo());

        if (self::tableExists()) {
            $orphanEntries = GatewayRefundEntry::where('payment_id', $payment->id)
                ->where(function ($query) {
                    $query->whereNull('refund_id')
                        ->orWhereHas('refund', fn ($q) => $q->whereNotIn(
                            'status',
                            Refund::RESERVED_STATUSES,
                        ));
                })
                ->when($excludeRefundId, fn ($q) => $q->where(
                    fn ($inner) => $inner->whereNull('refund_id')
                        ->orWhere('refund_id', '!=', $excludeRefundId)
                ))
                ->get();
            $reserved += (int) $orphanEntries->sum(
                fn (GatewayRefundEntry $entry) => $entry->reservedKobo()
            );
        }

        return $reserved;
    }

    /**
     * Sync the derived refunds.gateway_amount summary (and processed
     * confirmation) from the ledger. See the class docblock for the
     * exact derivation. Status/resolution/failure_reason are the
     * caller's business and are never touched here.
     */
    public function syncRefund(Refund $refund): array
    {
        $totals = $this->totals($refund);
        if ($totals['entries']->isEmpty()) {
            return $totals;
        }
        $amountKobo = PaymentService::kobo($refund->amount);
        $updates = [];

        if ($totals['original_processed']
            || $refund->status === Refund::STATUS_PROCESSED) {
            // Accept-able gateway total: processed entries only. A
            // still-pending duplicate stays out of this figure (it
            // reserves via the ledger and stays flagged), so accept
            // settles processed money only.
            $scalarKobo = $totals['processed'];
            if ($refund->status === Refund::STATUS_PROCESSED
                && $scalarKobo === $totals['accounted']
                && $refund->resolution === null) {
                $scalarKobo = null; // Merely restates settled accounting.
            }
            $updates['gateway_amount'] = $scalarKobo === null
                ? null : PaymentService::naira($scalarKobo);
            if ($totals['original_processed']
                && $refund->gateway_processed_confirmed_at === null) {
                $updates['gateway_processed_confirmed_at'] = now();
            }
        } elseif ($totals['processed'] > 0) {
            // Processed duplicate(s) on top of a still-pending
            // original: exposure, not confirmation. The original may
            // yet land at the requested / pending-max figure.
            $updates['gateway_amount'] = PaymentService::naira(
                $this->refundReservedKobo($refund)
            );
            $updates['gateway_processed_confirmed_at'] = null;
        } elseif ($totals['pending_reserved'] > 0) {
            $scalarKobo = $totals['pending_reserved'];
            $activePending = $totals['entries']->filter(
                fn (GatewayRefundEntry $e) => $e->status === GatewayRefundEntry::STATUS_PENDING
                    && $e->resolution !== 'dismissed'
            );
            if ($scalarKobo === $amountKobo
                && $activePending->count() === 1
                && $activePending->first()->isOriginal()) {
                $scalarKobo = null; // Ordinary pending refund.
            }
            $updates['gateway_amount'] = $scalarKobo === null
                ? null : PaymentService::naira($scalarKobo);
            if ($refund->status !== Refund::STATUS_PROCESSED) {
                $updates['gateway_processed_confirmed_at'] = null;
            }
        } else {
            // Only failed/dismissed entries: no gateway figure stands,
            // unless an admin resolution keeps it as the audit record.
            if ($refund->resolution === null) {
                $updates['gateway_amount'] = null;
                $updates['gateway_processed_confirmed_at'] = null;
            }
        }

        if ($updates !== []) {
            $refund->update($updates);
            $refund->refresh();
        }

        return $this->totals($refund);
    }

    /**
     * Allocate an accounted total across processed entries (original
     * first, then duplicates in first-seen order); pending/failed
     * entries account nothing. Called when accounting settles or
     * adjusts so sum(accounted_amount) always equals the refund's
     * accounted amount.
     */
    public function allocateAccounted(Refund $refund, int $accountedTotalKobo): void
    {
        $entries = $this->entriesFor($refund)
            ->sortBy(fn (GatewayRefundEntry $e) => [$e->isOriginal() ? 0 : 1, $e->id])
            ->values();
        // Dismissed entries keep exactly their accounted part and
        // are never allocated (or de-allocated) by an accept/manual
        // settlement of the adjudicated total.
        $remaining = $accountedTotalKobo - (int) $entries
            ->filter(fn (GatewayRefundEntry $e) => $e->isDismissed())
            ->sum(fn (GatewayRefundEntry $e) => $e->accountedKobo());
        foreach ($entries as $entry) {
            if ($entry->isDismissed()) {
                continue;
            }
            $portion = 0;
            if ($entry->status === GatewayRefundEntry::STATUS_PROCESSED
                && $remaining > 0) {
                $portion = min($remaining, $entry->amountKobo());
                $remaining -= $portion;
            }
            if ($entry->accountedKobo() !== $portion) {
                $entry->update([
                    'accounted_amount' => PaymentService::naira($portion),
                ]);
            }
        }
        // Accounted beyond the processed-entry sum (manual/no-id
        // settlement recorded on the original entry) stays on the
        // original entry so the sum remains truthful.
        if ($remaining > 0) {
            $original = $entries->first(
                fn (GatewayRefundEntry $e) => $e->isOriginal() && !$e->isDismissed()
            );
            if ($original) {
                $original->update([
                    'accounted_amount' => PaymentService::naira(
                        $original->accountedKobo() + $remaining
                    ),
                ]);
            }
        }
    }

    /**
     * Mark a refund's entries resolved after an admin accept
     * (processed entries accepted; pending duplicates untouched) or
     * dismissal with proof (every entry whose money is not accounted
     * is dismissed, so it stops reserving until a landing supersedes
     * the dismissal).
     */
    public function markEntriesResolved(
        Refund $refund,
        string $resolution,
        bool $onlyProcessedEntries = false,
    ): void {
        foreach ($this->entriesFor($refund) as $entry) {
            if ($resolution === 'accepted') {
                // Only fully accounted processed entries are
                // "accepted": an unaccounted processed duplicate
                // (e.g. accept-original-only) stays unresolved and
                // flagged until its own adjust/accept/dismiss exit.
                if ($entry->status === GatewayRefundEntry::STATUS_PROCESSED
                    && !$entry->isDismissed()
                    && $entry->accountedKobo() === $entry->amountKobo()
                    && $entry->resolution !== 'accepted') {
                    $entry->update([
                        'resolution' => 'accepted',
                        'resolved_at' => now(),
                    ]);
                }
                continue;
            }
            // dismissed
            if ($onlyProcessedEntries
                && $entry->status !== GatewayRefundEntry::STATUS_PROCESSED) {
                continue;
            }
            if ($entry->accountedKobo() < $entry->reservedKobo()
                || $entry->status === GatewayRefundEntry::STATUS_PENDING) {
                $entry->update([
                    'resolution' => 'dismissed',
                    'resolved_at' => now(),
                ]);
            }
        }
    }

    /**
     * Resolve one entry by gateway id (reconciliation dismiss/adjust
     * paths), ownership-guarded: a record may only resolve an entry
     * owned by its own refund, or an unmatched entry on its own
     * payment. A conflict/misrouted record pointing at a sibling's
     * entry can never dismiss/accept that entry or drop its
     * reservation. Dismissed entries are never flipped to accepted
     * (and vice versa) by a record resolution.
     */
    public function markEntryResolved(
        string $gateway,
        ?string $entryId,
        string $resolution,
        ?int $expectedRefundId = null,
        ?int $expectedPaymentId = null,
        bool $allowUnmatched = false,
        ?int $expectedAmountKobo = null,
        ?string $expectedStatus = null,
    ): bool {
        if ($entryId === null || $entryId === '' || !self::tableExists()) {
            return false;
        }
        $entry = $this->entryFor($gateway, $entryId);
        if (!$entry) {
            return false;
        }
        if ($expectedPaymentId !== null
            && (int) $entry->payment_id !== $expectedPaymentId) {
            return false;
        }
        if ($entry->refund_id !== null) {
            if ($expectedRefundId === null
                || (int) $entry->refund_id !== $expectedRefundId) {
                return false;
            }
        } elseif (!$allowUnmatched) {
            return false;
        }
        if ($entry->resolution !== null && $entry->resolution !== $resolution) {
            return false;
        }
        // CAS on the snapshot the admin adjudicated: if a racing
        // signal changed the amount/status, resolution must not
        // silently cover the new figure.
        if ($expectedAmountKobo !== null
            && $entry->amountKobo() !== $expectedAmountKobo) {
            return false;
        }
        if ($expectedStatus !== null && $entry->status !== $expectedStatus) {
            return false;
        }
        $updated = GatewayRefundEntry::whereKey($entry->id)
            ->where(fn ($q) => $q->whereNull('resolution')
                ->orWhere('resolution', $resolution))
            ->when($expectedStatus !== null,
                fn ($q) => $q->where('status', $expectedStatus))
            ->update([
                'resolution' => $resolution,
                'resolved_at' => now(),
                'updated_at' => now(),
            ]);

        return $updated === 1;
    }

    public function entryFor(string $gateway, ?string $entryId): ?GatewayRefundEntry
    {
        if ($entryId === null || $entryId === '' || !self::tableExists()) {
            return null;
        }

        return GatewayRefundEntry::where('gateway', $gateway)
            ->where('gateway_entry_id', $entryId)
            ->first();
    }
}
