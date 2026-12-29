<?php

namespace App\Http\Controllers\API;

use App\Models\Asset;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AssetController extends BaseApiController
{
    protected string $modelClass = Asset::class;

    protected string $resourceName = 'Assets';

    protected array $indexRelations = ['assignedToUser'];

    protected array $showRelations = ['assignedToUser', 'implementations'];

    protected array $searchableFields = ['name', 'asset_tag', 'hostname', 'ip_address', 'serial_number', 'notes'];

    protected array $sortableFields = ['id', 'name', 'asset_tag', 'hostname', 'created_at', 'updated_at'];

    protected function validateStore(Request $request): array
    {
        return $request->validate([
            'name' => 'required|string|max:255',
            'asset_tag' => ['required', 'string', 'max:255', Rule::unique('assets', 'asset_tag')],
            'serial_number' => 'nullable|string|max:255',
            'hostname' => 'nullable|string|max:255',
            'ip_address' => 'nullable|string|max:255',
            'mac_address' => 'nullable|string|max:255',
            'operating_system' => 'nullable|string|max:255',
            'os_version' => 'nullable|string|max:255',
            'manufacturer' => 'nullable|string|max:255',
            'model' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
            'is_active' => 'nullable|boolean',
            'asset_type_id' => 'nullable|exists:taxonomies,id',
            'category_id' => 'nullable|integer',
            'status_id' => 'nullable|exists:taxonomies,id',
            'assigned_to_user_id' => 'nullable|exists:users,id',
            'location_id' => 'nullable|integer',
            'building' => 'nullable|string|max:255',
            'floor' => 'nullable|string|max:255',
            'room' => 'nullable|string|max:255',
            'asset_criticality_id' => 'nullable|exists:taxonomies,id',
            'data_classification_id' => 'nullable|exists:taxonomies,id',
            'encryption_enabled' => 'nullable|boolean',
            'antivirus_installed' => 'nullable|boolean',
            'tags' => 'nullable|array',
        ]);
    }

    protected function validateUpdate(Request $request, $resource): array
    {
        return $request->validate([
            'name' => 'sometimes|string|max:255',
            'asset_tag' => ['sometimes', 'string', 'max:255', Rule::unique('assets', 'asset_tag')->ignore($resource->id)],
            'serial_number' => 'nullable|string|max:255',
            'hostname' => 'nullable|string|max:255',
            'ip_address' => 'nullable|string|max:255',
            'mac_address' => 'nullable|string|max:255',
            'operating_system' => 'nullable|string|max:255',
            'os_version' => 'nullable|string|max:255',
            'manufacturer' => 'nullable|string|max:255',
            'model' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
            'is_active' => 'nullable|boolean',
            'asset_type_id' => 'nullable|exists:taxonomies,id',
            'category_id' => 'nullable|integer',
            'status_id' => 'nullable|exists:taxonomies,id',
            'assigned_to_user_id' => 'nullable|exists:users,id',
            'location_id' => 'nullable|integer',
            'building' => 'nullable|string|max:255',
            'floor' => 'nullable|string|max:255',
            'room' => 'nullable|string|max:255',
            'asset_criticality_id' => 'nullable|exists:taxonomies,id',
            'data_classification_id' => 'nullable|exists:taxonomies,id',
            'encryption_enabled' => 'nullable|boolean',
            'antivirus_installed' => 'nullable|boolean',
            'tags' => 'nullable|array',
        ]);
    }
}
