<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|min:3|max:255',
            'email' => 'required|email|unique:users,email',
            // Laravel's native rule accepts any standard special character
            // rather than a closed hand-picked list — the previous regex
            // (/^...[A-Za-z\d@$!%*?&]+$/) silently rejected perfectly strong
            // passwords using e.g. '#', ';', or '_'.
            'password' => ['required', 'confirmed', Password::min(8)->mixedCase()->numbers()->symbols()],
            // Optional: this app is single-tenant in practice (see
            // AuthController::register(), which defaults to the deployment's
            // one organisation when omitted) — only kept accepting an
            // explicit id for a future multi-tenant signup flow.
            'org_id' => 'nullable|exists:organisations,id',
            // Self-registration can only ever create a field_agent account —
            // every other role must be granted by an admin (UserController::
            // store), never chosen by the registering user themselves.
            'role' => 'nullable|in:field_agent',
        ];
    }
}
