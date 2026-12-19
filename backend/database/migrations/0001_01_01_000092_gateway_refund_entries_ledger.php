<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Per-entry gateway refund ledger.
 *
 * refunds.gateway_amount was a single scalar trying to compose the
 * original gateway entry, amount corrections on that entry, duplicate
 * entries, pending duplicates and resolved-then-landed duplicates.
 * Those components do not compose in one number (a correction
 * overwrote the duplicate component, a duplicate amount change was
 * discarded, a resolved duplicate swallowed its landing, ...), so
 * every gateway refund entry now gets its own row:
 *
 *  - one row per gateway entry id (unique per gateway where an id is
 *    present; manual/no-id entries carry a null id), for the
 *    original entry, every duplicate, and every unmatched signal;
 *  - status pending|processed|failed, amount (latest gateway figure;
 *    for processed entries the corrected processed figure),
 *    max_pending_amount (largest pending figure seen — pending
 *    reservations never shrink), accounted_amount (the part of this
 *    entry already reflected in local accounting), kind
 *    original|duplicate|unmatched|manual, source
 *    webhook|refresh|gateway|manual|legacy, merchant-note refund id,
 *    first/last seen, and an admin resolution (dismissed|accepted)
 *    that a later processed landing / amount change supersedes.
 *
 * refunds.gateway_amount becomes a derived, synced summary (see
 * GatewayRefundLedger::syncRefund): the processed-entry sum once the
 * original entry has processed, otherwise the pending/duplicate
 * exposure. Reservations and caps are computed from the entries.
 *
 * Backfill: existing refunds get an original entry from
 * gateway_amount/reference/status; flagged/resolved duplicate and
 * unclaimed reconciliation records get their own entries, with the
 * original entry reduced by the duplicate components already folded
 * into the legacy scalar so the derived total is preserved.
 * Idempotent: safe to re-run (table/column guards + existence checks
 * before every insert), on PostgreSQL and SQLite.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('gateway_refund_entries')) {
            Schema::create('gateway_refund_entries', function (Blueprint $table) {
                $table->id();
                $table->foreignId('refund_id')->nullable()
                    ->constrained('refunds')->nullOnDelete();
                $table->foreignId('payment_id')
                    ->constrained('payments')->cascadeOnDelete();
                $table->string('gateway');
                // Gateway's own refund entry id. Nullable for
                // manual/no-id entries; unique per gateway where
                // present (NULLs are distinct in PG and SQLite).
                $table->string('gateway_entry_id')->nullable();
                $table->unsignedBigInteger('merchant_note_refund_id')->nullable();
                // original | duplicate | unmatched | manual
                $table->string('kind')->default('original');
                // pending | processed | failed
                $table->string('status')->default('pending');
                $table->decimal('amount', 12, 2)->default(0);
                $table->decimal('max_pending_amount', 12, 2)->default(0);
                $table->decimal('accounted_amount', 12, 2)->default(0);
                // webhook | refresh | gateway | manual | legacy
                $table->string('source')->default('legacy');
                // dismissed | accepted | null (unresolved)
                $table->string('resolution')->nullable();
                $table->timestamp('resolved_at')->nullable();
                $table->json('payload')->nullable();
                $table->timestamp('first_seen_at')->nullable();
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamps();

                $table->unique(['gateway', 'gateway_entry_id']);
                $table->index(['payment_id', 'status']);
                $table->index(['refund_id', 'status']);
                $table->index('merchant_note_refund_id');
            });
        }

        $this->backfill();
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_refund_entries');
    }

    private function kobo(mixed $naira): int
    {
        return (int) round(((float) $naira) * 100);
    }

    private function naira(int $kobo): string
    {
        return number_format($kobo / 100, 2, '.', '');
    }

    private function backfill(): void
    {
        if (!Schema::hasTable('refunds') || !Schema::hasTable('payments')) {
            return;
        }

        // Duplicate/unclaimed reconciliation records first: their
        // amounts are components of the legacy scalar total, so the
        // original entry below is reduced by them.
        $refundsById = DB::table('refunds')->orderBy('id')->get()
            ->keyBy(fn ($refund) => (int) $refund->id);
        $duplicateComponents = []; // refund_id => kobo folded into gateway_amount
        $countedComponents = []; // refund_id:entry_id => true (dedupe)
        $records = Schema::hasTable('payment_reconciliations')
            ? DB::table('payment_reconciliations')
                ->whereIn('reason', ['duplicate_gateway_refund', 'unclaimed_gateway_refund'])
                ->orderBy('id')
                ->get()
            : collect();

        foreach ($records as $record) {
            $payload = is_string($record->payload ?? null)
                ? json_decode($record->payload, true)
                : ($record->payload ?? null);
            $payload = is_array($payload) ? $payload : [];
            $gatewayStatus = match (strtolower((string) ($payload['gateway_status'] ?? 'processed'))) {
                'processed', 'completed', 'success', 'successful' => 'processed',
                'failed' => 'failed',
                default => 'pending',
            };
            $amountKobo = $this->kobo($record->amount ?? 0);
            $entryId = (string) $record->gateway_reference;
            $payloadEntryId = isset($payload['gateway_refund_id'])
                ? (string) $payload['gateway_refund_id'] : null;
            $linkedRefund = $record->refund_id
                ? ($refundsById[(int) $record->refund_id] ?? null) : null;

            // Conflict/invalid record shapes (reference suffixed
            // :conflict:/:negative:/:correction:, or payload entry
            // id differing from the reference) point at another
            // refund's entry: never mint a bogus entry for them and
            // never count them as a duplicate component.
            if ($amountKobo < 0
                || !empty($payload['invalid_negative_amount'])
                || str_contains($entryId, ':conflict:')
                || str_contains($entryId, ':negative:')
                || str_contains($entryId, ':correction:')
                || ($payloadEntryId !== null && $payloadEntryId !== ''
                    && $payloadEntryId !== $entryId
                    && $record->reason === 'duplicate_gateway_refund')) {
                continue;
            }

            // Adjustment shape: an adjust-created refund's entry is
            // its original, fully accounted — not a duplicate
            // component reducing a zero-amount original.
            $isAdjustmentOriginal = $linkedRefund !== null
                && ($linkedRefund->resolution ?? null) === 'reconciliation_adjusted'
                && $record->status === 'resolved_adjusted'
                && (string) ($linkedRefund->gateway_refund_reference ?? '') === $entryId;

            if ($record->refund_id && $record->reason === 'duplicate_gateway_refund'
                && !$isAdjustmentOriginal) {
                // Processed duplicates were summed into the scalar.
                // Pending duplicates only while the scalar is still
                // pending exposure (in-flight, unconfirmed): once
                // settled/parked the scalar is processed-only and a
                // stale included_amount must not reduce the original.
                $includedKobo = match (true) {
                    $gatewayStatus === 'processed' => $amountKobo,
                    $gatewayStatus === 'pending'
                        && $linkedRefund !== null
                        && in_array($linkedRefund->status, ['processing', 'approved'], true)
                        && empty($linkedRefund->gateway_processed_confirmed_at ?? null)
                        && ($linkedRefund->gateway_amount ?? null) !== null
                        => $this->kobo($payload['included_amount'] ?? 0),
                    default => 0,
                };
                $componentKey = (int) $record->refund_id . ':' . $entryId;
                if (!isset($countedComponents[$componentKey])) {
                    $countedComponents[$componentKey] = true;
                    $duplicateComponents[(int) $record->refund_id] =
                        ($duplicateComponents[(int) $record->refund_id] ?? 0) + $includedKobo;
                }
            }

            $paymentId = $linkedRefund->payment_id ?? $record->payment_id;
            if (!$paymentId || $entryId === '') {
                continue;
            }
            $exists = DB::table('gateway_refund_entries')
                ->where('gateway', $record->gateway)
                ->where('gateway_entry_id', $entryId)
                ->exists();
            if ($exists) {
                continue;
            }

            $noteRefundId = $record->refund_id;
            if (isset($payload['merchant_note']) && is_string($payload['merchant_note'])
                && preg_match('/Refund #(\d+)/', $payload['merchant_note'], $m)) {
                $noteRefundId = (int) $m[1];
            }

            DB::table('gateway_refund_entries')->insert([
                'refund_id' => $record->refund_id,
                'payment_id' => $paymentId,
                'gateway' => $record->gateway,
                'gateway_entry_id' => $entryId,
                'merchant_note_refund_id' => $noteRefundId,
                'kind' => $isAdjustmentOriginal
                    ? 'original'
                    : ($record->refund_id ? 'duplicate' : 'unmatched'),
                'status' => $gatewayStatus,
                'amount' => $this->naira(max(0, $amountKobo)),
                'max_pending_amount' => $this->naira(
                    $gatewayStatus === 'pending' ? max(0, $amountKobo) : 0
                ),
                'accounted_amount' => $isAdjustmentOriginal
                    ? $this->naira(max(0, $amountKobo)) : '0.00',
                'source' => 'legacy',
                'resolution' => match ($record->status) {
                    'resolved_dismissed' => 'dismissed',
                    'resolved_adjusted' => 'accepted',
                    default => null,
                },
                'resolved_at' => $record->resolved_at ?? null,
                'payload' => json_encode(['legacy_reconciliation_id' => $record->id]),
                'first_seen_at' => $record->created_at ?? now(),
                'last_seen_at' => $record->updated_at ?? now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $refunds = DB::table('refunds')->orderBy('id')->get();
        foreach ($refunds as $refund) {
            $hasOriginal = DB::table('gateway_refund_entries')
                ->where('refund_id', $refund->id)
                ->whereIn('kind', ['original', 'manual'])
                ->exists();
            if ($hasOriginal) {
                continue;
            }
            $reference = $refund->gateway_refund_reference ?? null;
            $gatewayAmount = $refund->gateway_amount ?? null;
            if ($reference === null && $gatewayAmount === null
                && $refund->status !== 'processed') {
                continue; // Never reached the gateway: no entry yet.
            }
            $existingReferenceEntry = $reference !== null
                ? DB::table('gateway_refund_entries')
                    ->where('gateway', $refund->gateway)
                    ->where('gateway_entry_id', (string) $reference)
                    ->first()
                : null;
            if ($existingReferenceEntry
                && $existingReferenceEntry->refund_id !== null
                && (int) $existingReferenceEntry->refund_id !== (int) $refund->id) {
                // Reference points at a sibling's entry (misroute):
                // never steal it or mint a second entry for the
                // same gateway money.
                continue;
            }

            $response = is_string($refund->gateway_response ?? null)
                ? json_decode($refund->gateway_response, true)
                : ($refund->gateway_response ?? null);
            $responseStatus = strtolower((string) (is_array($response)
                ? ($response['status'] ?? '') : ''));
            $confirmed = !empty($refund->gateway_processed_confirmed_at ?? null)
                || in_array($responseStatus, ['processed', 'completed', 'success', 'successful'], true);

            $status = match (true) {
                $refund->status === 'processed' || $confirmed => 'processed',
                $refund->status === 'failed' => 'failed',
                default => 'pending',
            };

            $totalKobo = max(0, $gatewayAmount !== null
                ? $this->kobo($gatewayAmount)
                : $this->kobo($refund->amount));
            $amountKobo = max(
                0,
                $totalKobo - ($duplicateComponents[(int) $refund->id] ?? 0),
            );
            // Settled refunds: accounted money is the refund amount,
            // allocated to the original entry first (capped at its
            // figure; any remainder belongs to duplicate entries and
            // is allocated below).
            $accountedKobo = $refund->status === 'processed'
                ? min($this->kobo($refund->amount), $amountKobo)
                : 0;

            if ($existingReferenceEntry) {
                // Entry already recorded as duplicate/unmatched
                // under this refund's own reference: adopt it as
                // the original with the derived original figure.
                DB::table('gateway_refund_entries')
                    ->where('id', $existingReferenceEntry->id)
                    ->update([
                        'refund_id' => $refund->id,
                        'payment_id' => $refund->payment_id,
                        'kind' => 'original',
                        'status' => $status,
                        'amount' => $this->naira($amountKobo),
                        'max_pending_amount' => $this->naira(
                            $status === 'pending' ? $amountKobo : 0
                        ),
                        'accounted_amount' => $this->naira($accountedKobo),
                        'resolution' => match ($refund->resolution ?? null) {
                            'correction_dismissed_with_proof', 'marked_failed_with_proof' => 'dismissed',
                            'accepted_gateway_amount', 'manual_confirmed_processed',
                            'reconciliation_adjusted' => 'accepted',
                            default => $existingReferenceEntry->resolution,
                        },
                        'updated_at' => now(),
                    ]);
            } else {
            DB::table('gateway_refund_entries')->insert([
                'refund_id' => $refund->id,
                'payment_id' => $refund->payment_id,
                'gateway' => $refund->gateway,
                'gateway_entry_id' => $reference !== null ? (string) $reference : null,
                'merchant_note_refund_id' => $refund->id,
                'kind' => 'original',
                'status' => $status,
                'amount' => $this->naira($amountKobo),
                'max_pending_amount' => $this->naira(
                    $status === 'pending' ? $amountKobo : 0
                ),
                'accounted_amount' => $this->naira($accountedKobo),
                'source' => 'legacy',
                'resolution' => match ($refund->resolution ?? null) {
                    'correction_dismissed_with_proof', 'marked_failed_with_proof' => 'dismissed',
                    'accepted_gateway_amount', 'manual_confirmed_processed',
                    'reconciliation_adjusted' => 'accepted',
                    default => null,
                },
                'resolved_at' => ($refund->resolution ?? null) ? $refund->updated_at : null,
                'payload' => json_encode(['legacy_backfill' => true]),
                'first_seen_at' => $refund->created_at ?? now(),
                'last_seen_at' => $refund->updated_at ?? now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            }

            // Allocate any settled remainder to duplicate entries so
            // accounted sums to the settled refund amount.
            if ($refund->status === 'processed') {
                $remainderKobo = $this->kobo($refund->amount) - $accountedKobo;
                if ($remainderKobo > 0) {
                    $duplicates = DB::table('gateway_refund_entries')
                        ->where('refund_id', $refund->id)
                        ->where('kind', 'duplicate')
                        ->where('status', 'processed')
                        ->where(function ($query) {
                            $query->whereNull('resolution')
                                ->orWhere('resolution', '!=', 'dismissed');
                        })
                        ->orderBy('id')
                        ->get();
                    foreach ($duplicates as $duplicate) {
                        if ($remainderKobo <= 0) {
                            break;
                        }
                        $portionKobo = min($remainderKobo, $this->kobo($duplicate->amount));
                        DB::table('gateway_refund_entries')
                            ->where('id', $duplicate->id)
                            ->update([
                                'accounted_amount' => $this->naira(
                                    $this->kobo($duplicate->accounted_amount) + $portionKobo
                                ),
                            ]);
                        $remainderKobo -= $portionKobo;
                    }
                }
            }
        }
    }
};
