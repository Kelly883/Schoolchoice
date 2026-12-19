<?php

namespace App\Features\Auth\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Decision (final audit): student self-registration is KEPT.
 * A self-registered student account is inert until the school
 * office links it to a student record (admin Students -> link
 * login, or enrollment conversion with student_email); unlinked
 * students get a clear STUDENT_NOT_LINKED state from every portal
 * endpoint. Removing self-registration would break students the
 * office intends to link by email.
 */
class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => strtolower(trim($this->input('email')))]);
        }
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|string|min:10|max:72|confirmed',
            'role' => 'nullable|in:parent,student',
        ];
    }
}
