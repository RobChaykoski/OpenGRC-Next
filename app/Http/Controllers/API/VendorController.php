<?php

namespace App\Http\Controllers\API;

use App\Enums\VendorRiskRating;
use App\Enums\VendorStatus;
use App\Models\Vendor;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class VendorController extends BaseApiController
{
    protected string $modelClass = Vendor::class;

    protected string $resourceName = 'Vendors';

    protected array $indexRelations = [];

    protected array $showRelations = [];

    protected array $searchableFields = ['name', 'description', 'contact_name', 'contact_email', 'contact_phone'];

    protected array $sortableFields = ['id', 'name', 'risk_rating', 'risk_score', 'status', 'created_at', 'updated_at'];

    protected function validateStore(Request $request): array
    {
        return $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'url' => 'nullable|url|max:512',
            'contact_name' => 'nullable|string|max:255',
            'contact_email' => 'nullable|email|max:255',
            'contact_phone' => 'nullable|string|max:255',
            'address' => 'nullable|string',
            'notes' => 'nullable|string',
            'vendor_manager_id' => 'required|exists:users,id',
            'status' => ['nullable', Rule::enum(VendorStatus::class)],
            'risk_rating' => ['nullable', Rule::enum(VendorRiskRating::class)],
        ]);
    }

    protected function validateUpdate(Request $request, $resource): array
    {
        return $request->validate([
            'name' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'url' => 'nullable|url|max:512',
            'contact_name' => 'nullable|string|max:255',
            'contact_email' => 'nullable|email|max:255',
            'contact_phone' => 'nullable|string|max:255',
            'address' => 'nullable|string',
            'notes' => 'nullable|string',
            'vendor_manager_id' => 'sometimes|exists:users,id',
            'status' => ['sometimes', Rule::enum(VendorStatus::class)],
            'risk_rating' => ['sometimes', Rule::enum(VendorRiskRating::class)],
        ]);
    }
}
