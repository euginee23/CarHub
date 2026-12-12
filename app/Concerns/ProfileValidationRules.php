<?php

namespace App\Concerns;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

trait ProfileValidationRules
{
    /**
     * Get the validation rules used to validate user profiles.
     *
     * @return array<string, array<int, ValidationRule|Closure|array<mixed>|string>>
     */
    protected function profileRules(?int $userId = null): array
    {
        return [
            'name' => $this->nameRules(),
            'email' => $this->emailRules($userId),
        ];
    }

    /**
     * Get the validation rules used to validate a person's real, full name: letters
     * only, with single spaces, periods ("Ma."), hyphens, and apostrophes between them.
     * Symbol runs like ">>>>" or "....", digits, and one-word names are refused.
     *
     * @return array<int, ValidationRule|Closure|array<mixed>|string>
     */
    protected function nameRules(): array
    {
        return [
            'required',
            'string',
            'max:255',
            function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value)) {
                    return;
                }

                $word = "(?:\p{L}\p{M}*)+";

                if (preg_match("/^{$word}(?:(?:\. ?|[ '’-]){$word})*\.?$/u", $value) !== 1) {
                    $fail(__('Use your real name: letters only. Spaces, periods (Ma.), hyphens, and apostrophes are allowed between letters.'));

                    return;
                }

                if (preg_match('/(\p{L})\1{2,}/iu', $value) === 1) {
                    $fail(__('Use your real name, as it appears on your ID.'));

                    return;
                }

                if (count(explode(' ', $value)) < 2) {
                    $fail(__('Enter your first and last name, as they appear on your ID.'));
                }
            },
        ];
    }

    /**
     * Get the validation rules used to validate user emails.
     *
     * @return array<int, ValidationRule|array<mixed>|string>
     */
    protected function emailRules(?int $userId = null): array
    {
        return [
            'required',
            'string',
            'email',
            'max:255',
            $userId === null
                ? Rule::unique(User::class)
                : Rule::unique(User::class)->ignore($userId),
        ];
    }
}
