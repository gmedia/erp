<?php

namespace App\Http\Resources\Employees;

use App\Http\Resources\Concerns\ExposesCustomFields;
use App\Http\Resources\Users\UserResource;
use App\Models\Employee;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * @mixin Employee
 *
 * @property-read Carbon|null $tenure
 */
class EmployeeResource extends JsonResource
{
    use ExposesCustomFields;

    /**
     * Transform the resource into an array.
     *
     * @param  Request  $request
     */
    public function toArray($request): array
    {
        // Accessing the relation lazy-loads when not eager loaded (index endpoints eager load it).
        $currentEmployment = $this->currentEmployment;
        $employmentsLoaded = $this->resource->relationLoaded('employments');

        $data = [
            'id' => $this->id,
            'ulid' => $this->ulid,
            'employee_id' => $this->employee_id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'user_id' => $this->user_id,
            'tenure' => $this->tenure?->toDateString(),
            'current_employment' => $currentEmployment
                ? new EmploymentResource($currentEmployment)
                : null,
            'employments' => $employmentsLoaded
                ? EmploymentResource::collection($this->employments)
                : [],
            'user' => $this->whenLoaded('user', fn () => new UserResource($this->user)),
            'permissions' => $this->whenLoaded('permissions'),
            'created_at' => $this->created_at?->toDateTimeString(),
            'updated_at' => $this->updated_at?->toDateTimeString(),
        ];

        $customFields = $this->customFieldsPayload($request);

        if ($customFields !== null) {
            $data['custom_fields'] = $customFields;
        }

        return $data;
    }

    protected function customFieldEntity(): string
    {
        return 'employees';
    }
}
