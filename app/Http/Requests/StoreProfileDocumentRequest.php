<?php

namespace App\Http\Requests;

use App\Enums\DocumentAssetKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreProfileDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $kind = (string) $this->input('kind');
        $isPhoto = $kind === DocumentAssetKind::Photo->value;

        return [
            'kind' => ['required', 'string', Rule::in(DocumentAssetKind::values())],
            'document' => $isPhoto
                ? ['required', 'file', 'max:5120', 'mimetypes:image/jpeg,image/png,image/webp']
                : ['required', 'file', 'max:25600', 'mimetypes:application/pdf,image/jpeg,image/png,image/webp'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $kind = (string) $this->input('kind');
            if ($kind !== DocumentAssetKind::Photo->value) {
                return;
            }

            $file = $this->file('document');
            if ($file === null) {
                return;
            }

            $mime = (string) ($file->getMimeType() ?: '');
            if (str_starts_with($mime, 'image/')) {
                return;
            }

            $validator->errors()->add('document', 'The photo must be a JPEG, PNG, or WebP image.');
        });
    }
}
