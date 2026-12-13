<?php

namespace App\Http\Controllers;

use App\Events\CandidateMatchRecomputeRequested;
use App\Http\Requests\UpdateProfileRequest;
use App\Models\Profile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    private const MATCH_INPUT_FIELDS = [
        'industry',
        'province',
        'language',
        'education',
        'desired_path',
        'desired_path_types',
        'preferred_occupation',
    ];

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $profile = $user->ensureProfile();
        $user->loadMissing('cvAsset');

        return response()->json($profile->toOwnerArray($user->cvAsset));
    }

    public function update(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        $profile = $user->ensureProfile();
        $fields = $request->validatedFields();

        if ($fields !== []) {
            $before = $this->matchInputSnapshot($profile);
            $profile->fill($fields);
            $profile->syncEducationFromEntriesIfEmpty();
            $profile->markFieldsEdited(array_keys($fields));
            $profile->save();

            if ($before !== $this->matchInputSnapshot($profile)) {
                CandidateMatchRecomputeRequested::dispatch($user->id);
            }
        }

        $user->loadMissing('cvAsset');

        return response()->json($profile->toOwnerArray($user->cvAsset));
    }

    /**
     * @return array<string, string|list<mixed>|null>
     */
    private function matchInputSnapshot(Profile $profile): array
    {
        $snapshot = [];

        foreach (self::MATCH_INPUT_FIELDS as $field) {
            $value = $profile->{$field};
            if (is_array($value)) {
                $snapshot[$field] = array_values($value);
            } elseif (is_string($value)) {
                $snapshot[$field] = $value;
            } else {
                $snapshot[$field] = null;
            }
        }

        return $snapshot;
    }
}
