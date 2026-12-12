<?php

namespace App\Http\Requests\Catalog;

use App\Enums\CatalogStatus;
use Illuminate\Foundation\Http\FormRequest;

class CatalogListRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['sometimes', 'in:music,music_video'],
            // One status, or several separated by commas (e.g. status=under_review,approved).
            'status' => ['sometimes', 'nullable', 'string', 'max:200', function (string $attribute, mixed $value, \Closure $fail): void {
                $allowed = array_column(CatalogStatus::cases(), 'value');
                foreach (explode(',', (string) $value) as $status) {
                    if (! in_array($status, $allowed, true)) {
                        $fail('The selected status is invalid.');

                        return;
                    }
                }
            }],
            'search' => ['sometimes', 'string', 'max:255'],
            'artist' => ['sometimes', 'string', 'max:255'],
            'sort' => ['sometimes', 'in:release_date'], // Only the admin queue applies it.
            'has_change_request' => ['sometimes', 'boolean'],
            'assigned_admin_id' => [$this->is('api/admin/*') ? 'sometimes' : 'prohibited', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
