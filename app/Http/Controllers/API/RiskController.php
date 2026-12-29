<?php

namespace App\Http\Controllers\API;

use App\Enums\RiskStatus;
use App\Models\Risk;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RiskController extends BaseApiController
{
    protected string $modelClass = Risk::class;

    protected string $resourceName = 'Risks';

    protected array $showRelations = ['implementations'];

    protected array $searchableFields = ['code', 'name', 'description'];

    protected array $sortableFields = ['id', 'code', 'name', 'status', 'inherent_risk', 'residual_risk', 'created_at', 'updated_at'];

    protected function validateStore(Request $request): array
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:255', 'unique:risks,code'],
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'status' => ['nullable', Rule::enum(RiskStatus::class)],
            'owner_id' => 'nullable|exists:users,id',
            'inherent_likelihood' => 'nullable|integer|min:1|max:5',
            'inherent_impact' => 'nullable|integer|min:1|max:5',
            'residual_likelihood' => 'nullable|integer|min:1|max:5',
            'residual_impact' => 'nullable|integer|min:1|max:5',
            'is_active' => 'nullable|boolean',
        ]);

        $data['code'] ??= (string) Risk::next();

        return $this->withRiskScores($data);
    }

    protected function validateUpdate(Request $request, $resource): array
    {
        $data = $request->validate([
            'code' => ['sometimes', 'string', 'max:255', Rule::unique('risks', 'code')->ignore($resource->id)],
            'name' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'status' => ['sometimes', Rule::enum(RiskStatus::class)],
            'owner_id' => 'nullable|exists:users,id',
            'inherent_likelihood' => 'sometimes|integer|min:1|max:5',
            'inherent_impact' => 'sometimes|integer|min:1|max:5',
            'residual_likelihood' => 'sometimes|integer|min:1|max:5',
            'residual_impact' => 'sometimes|integer|min:1|max:5',
            'is_active' => 'sometimes|boolean',
        ]);

        return $this->withRiskScores($data, $resource);
    }

    /**
     * Keep derived scores consistent with their likelihood and impact inputs.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withRiskScores(array $data, ?Risk $existing = null): array
    {
        $inherentLikelihood = (int) ($data['inherent_likelihood'] ?? $existing?->inherent_likelihood ?? 3);
        $inherentImpact = (int) ($data['inherent_impact'] ?? $existing?->inherent_impact ?? 3);
        $residualLikelihood = (int) ($data['residual_likelihood'] ?? $existing?->residual_likelihood ?? 3);
        $residualImpact = (int) ($data['residual_impact'] ?? $existing?->residual_impact ?? 3);

        $data['inherent_risk'] = $inherentLikelihood * $inherentImpact;
        $data['residual_risk'] = $residualLikelihood * $residualImpact;

        return $data;
    }
}
