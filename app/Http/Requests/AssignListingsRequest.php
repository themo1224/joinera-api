<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AssignListingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'listingIds' => ['required', 'array', 'min:1', 'max:50'],
            'listingIds.*' => ['integer', 'min:1', 'distinct'],
            'userIds' => ['required', 'array', 'min:1', 'max:50'],
            'userIds.*' => ['integer', 'min:1', 'distinct'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
