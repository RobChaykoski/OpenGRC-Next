<?php

namespace App\Http\Controllers\API;

use App\Enums\StandardStatus;
use App\Models\Standard;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StandardController extends BaseApiController
{
    protected string $modelClass = Standard::class;

    protected string $resourceName = 'Standards';

    protected array $indexRelations = [];

    protected array $showRelations = ['controls', 'programs'];

    protected array $searchableFields = ['code', 'name', 'description', 'authority'];

    protected array $sortableFields = ['id', 'code', 'name', 'status', 'created_at', 'updated_at'];

    protected function validateStore(Request $request): array
    {
        $data = $request->validate([
            'code' => 'required|string|max:255|unique:standards,code',
            'name' => 'required|string|max:255',
            'authority' => 'required|string|max:255',
            'reference_url' => 'nullable|url|max:512',
            'description' => 'nullable|string',
            'status' => ['nullable', Rule::enum(StandardStatus::class)],
        ]);

        $data['description'] ??= '';
        $data['status'] ??= StandardStatus::DRAFT->value;

        return $data;
    }

    protected function validateUpdate(Request $request, $resource): array
    {
        $data = $request->validate([
            'code' => ['sometimes', 'string', 'max:255', Rule::unique('standards', 'code')->ignore($resource->id)],
            'name' => 'sometimes|string|max:255',
            'authority' => 'sometimes|string|max:255',
            'reference_url' => 'nullable|url|max:512',
            'description' => 'sometimes|nullable|string',
            'status' => ['sometimes', Rule::enum(StandardStatus::class)],
        ]);

        if (array_key_exists('description', $data) && $data['description'] === null) {
            $data['description'] = '';
        }

        return $data;
    }
}
