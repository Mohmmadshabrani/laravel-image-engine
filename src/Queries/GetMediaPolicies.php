<?php

namespace Shabrani\ImageEngine\Queries;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Shabrani\ImageEngine\Enums\MediaType;
use Shabrani\ImageEngine\Support\Purposes;

/**
 * The upload rules of every purpose the signed-in user may upload to, so the browser can
 * reject or shrink a file before it starts.
 */
class GetMediaPolicies
{
    public function __invoke(Request $request): JsonResponse
    {
        $policies = [];

        foreach (Purposes::all() as $purpose) {
            $policy = $purpose->policy();

            if (! $request->user()->can($policy->uploadPermission)) {
                continue;
            }

            $policies[] = [
                'purpose' => $purpose->value,
                'mimes' => array_map(fn (MediaType $type) => $type->value, $policy->types),
                'extensions' => array_merge(...array_map(fn (MediaType $type) => $type->extensions(), $policy->types)),
                'max_bytes' => $policy->maxBytes,
                'max_per_owner' => $policy->maxPerOwner,
                'client_max_edge' => $policy->clientMaxEdge,
            ];
        }

        return response()->json([
            'data' => $policies,
            'part_size' => (int) config('image-engine.part_size'),
            'header_bytes' => (int) config('image-engine.header_bytes'),
        ]);
    }
}
