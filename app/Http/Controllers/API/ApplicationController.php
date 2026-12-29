<?php

namespace App\Http\Controllers\API;

use App\Enums\ApplicationStatus;
use App\Enums\ApplicationType;
use App\Models\Application;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ApplicationController extends BaseApiController
{
    protected string $modelClass = Application::class;

    protected string $resourceName = 'Applications';

    protected array $indexRelations = ['vendor'];

    protected array $showRelations = ['vendor', 'owner'];

    protected array $searchableFields = ['name', 'description', 'vendor.name'];

    protected array $sortableFields = ['id', 'name', 'type', 'status', 'created_at', 'updated_at'];

    protected function validateStore(Request $request): array
    {
        return $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'notes' => 'nullable|string',
            'vendor_id' => 'required|exists:vendors,id',
            'owner_id' => 'required|exists:users,id',
            'type' => ['nullable', Rule::enum(ApplicationType::class)],
            'url' => 'nullable|url|max:512',
            'status' => ['nullable', Rule::enum(ApplicationStatus::class)],
            'source' => 'nullable|string|max:255',
            'external_key' => 'nullable|string|max:255',
        ]);
    }

    protected function validateUpdate(Request $request, $resource): array
    {
        return $request->validate([
            'name' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'notes' => 'nullable|string',
            'vendor_id' => 'sometimes|exists:vendors,id',
            'owner_id' => 'sometimes|exists:users,id',
            'type' => ['sometimes', Rule::enum(ApplicationType::class)],
            'url' => 'nullable|url|max:512',
            'status' => ['sometimes', Rule::enum(ApplicationStatus::class)],
            'source' => 'nullable|string|max:255',
            'external_key' => 'nullable|string|max:255',
        ]);
    }
}
