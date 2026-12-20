<?php

namespace App\Features\Contact\Controllers;

use App\Features\Notifications\Services\NotificationService;
use App\Http\Controllers\Controller;
use App\Models\ContactMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ContactController extends Controller
{
    /**
     * POST contact {name, email, phone?, subject?, message}
     * Stores the enquiry in contact_messages for staff follow-up.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'phone' => 'nullable|string|max:30',
            'subject' => 'nullable|string|max:255',
            'message' => 'required|string|max:5000',
        ]);

        $contactMessage = ContactMessage::create([
            ...$validated,
            'email' => strtolower(trim($validated['email'])),
            'status' => 'new',
            'ip_address' => $request->ip(),
        ]);

        // In-app heads-up for admins + admissions officers. The
        // enquiry is already stored; a notification failure must
        // never fail the public submit.
        try {
            app(NotificationService::class)->contactEnquiryReceived($contactMessage);
            // Acknowledgement to the enquirer (queued mail).
            app(NotificationService::class)->enquiryAcknowledgement($contactMessage);
        } catch (\Throwable $e) {
            Log::warning('Enquiry notification failed', [
                'contact_message_id' => $contactMessage->id,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Thank you for contacting us. We will get back to you soon.',
            'data' => ['id' => $contactMessage->id],
        ], 201);
    }
}
