<?php

namespace App\Http\Controllers\API;

use App\Enums\Applicability;
use App\Enums\ControlCategory;
use App\Enums\ControlEnforcementCategory;
use App\Enums\ControlType;
use App\Enums\Effectiveness;
use App\Models\Control;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ControlController extends BaseApiController
{
    protected string $modelClass = Control::class;

    protected string $resourceName = 'Controls';

    protected array $indexRelations = ['standard'];

    protected array $showRelations = ['standard', 'implementations', 'controlOwner'];

    protected array $searchableFields = ['code', 'title', 'description', 'standard.code', 'standard.name'];

    protected array $sortableFields = ['id', 'code', 'title', 'applicability', 'effectiveness', 'created_at', 'updated_at'];

    protected function validateStore(Request $request): array
    {
        $data = $request->validate([
            'standard_id' => 'required|exists:standards,id',
            'code' => 'required|string|max:255',
            'title' => 'required|string|max:1024',
            'description' => 'nullable|string',
            'discussion' => 'nullable|string',
            'test' => 'nullable|string',
            'applicability' => ['nullable', Rule::enum(Applicability::class)],
            'effectiveness' => ['nullable', Rule::enum(Effectiveness::class)],
            'type' => ['nullable', Rule::enum(ControlType::class)],
            'category' => ['nullable', Rule::enum(ControlCategory::class)],
            'enforcement' => ['nullable', Rule::enum(ControlEnforcementCategory::class)],
            'control_owner_id' => 'nullable|exists:users,id',
        ]);

        $data['description'] ??= '';

        return $data;
    }

    protected function validateUpdate(Request $request, $resource): array
    {
        $data = $request->validate([
            'standard_id' => 'sometimes|exists:standards,id',
            'code' => 'sometimes|string|max:255',
            'title' => 'sometimes|string|max:1024',
            'description' => 'sometimes|nullable|string',
            'discussion' => 'nullable|string',
            'test' => 'nullable|string',
            'applicability' => ['sometimes', Rule::enum(Applicability::class)],
            'effectiveness' => ['sometimes', Rule::enum(Effectiveness::class)],
            'type' => ['sometimes', Rule::enum(ControlType::class)],
            'category' => ['sometimes', Rule::enum(ControlCategory::class)],
            'enforcement' => ['sometimes', Rule::enum(ControlEnforcementCategory::class)],
            'control_owner_id' => 'nullable|exists:users,id',
        ]);

        if (array_key_exists('description', $data) && $data['description'] === null) {
            $data['description'] = '';
        }

        return $data;
    }
}
