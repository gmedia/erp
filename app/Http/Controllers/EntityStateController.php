<?php

namespace App\Http\Controllers;

use App\Actions\EntityStates\AssignPipelineAction;
use App\Actions\EntityStates\EvaluateGuardAction;
use App\Actions\EntityStates\ExecuteTransitionAction;
use App\Exceptions\ApiErrorException;
use App\Http\Requests\EntityStates\ExecuteTransitionRequest;
use App\Http\Resources\EntityStates\EntityStateResource;
use App\Http\Resources\EntityStates\StateTimelineResource;
use App\Models\Concerns\HasPublicUlid;
use App\Models\PipelineTransition;
use Illuminate\Http\JsonResponse;

class EntityStateController extends Controller
{
    public function __construct(
        protected AssignPipelineAction $assignPipelineAction,
        protected EvaluateGuardAction $evaluateGuardAction,
        protected ExecuteTransitionAction $executeTransitionAction
    ) {}

    /**
     * Get the current pipeline state and available transitions for an entity.
     */
    public function getState(string $entityType, string $entityId): JsonResponse
    {
        $entity = $this->resolveEntity($entityType, $entityId);

        // Auto-assign pipeline if entity doesn't have one
        if (! method_exists($entity, 'pipelineEntityState')) {
            abort(400, "Entity type {$entityType} does not support pipelines.");
        }

        $entityState = $entity->pipelineEntityState()
            ->with(['pipeline', 'currentState', 'lastTransitionedBy'])
            ->first();

        if (! $entityState) {
            $entityState = $this->assignPipelineAction->execute($entity);
            if (! $entityState) {
                throw ApiErrorException::translated(
                    404,
                    'entity_state.no_active_pipeline',
                    'entity_state_api.no_active_pipeline',
                );
            }
            $entityState->load(['pipeline', 'currentState', 'lastTransitionedBy']);
        }

        // Load available transitions for the current state
        $transitions = PipelineTransition::where('pipeline_id', $entityState->pipeline_id)
            ->where('from_state_id', $entityState->current_state_id)
            ->with(['toState'])
            ->orderBy('sort_order')
            ->get();

        // Check guards and permissions for each transition
        $availableTransitions = $transitions->map(function ($transition) use ($entity) {
            // Check permission
            $hasPermission = ! $transition->required_permission
                || auth()->user()?->employee?->hasPermission($transition->required_permission);

            // Evaluate Guards
            $guardFailures = [];
            if ($hasPermission) {
                $guardFailures = $this->evaluateGuardAction->execute($transition, $entity);
            }

            return [
                'id' => $transition->id,
                'code' => $transition->code,
                'name' => $transition->name,
                'description' => $transition->description,
                'to_state' => [
                    'id' => $transition->toState->id,
                    'name' => $transition->toState->name,
                    'color' => $transition->toState->color,
                    'icon' => $transition->toState->icon,
                ],
                'requires_comment' => $transition->requires_comment,
                'requires_confirmation' => $transition->requires_confirmation,
                'is_allowed' => $hasPermission && empty($guardFailures),
                'rejection_reasons' => $hasPermission
                    ? $guardFailures
                    : ['You do not have permission to execute this transition.'],
            ];
        });

        // Attach transitions to the resource
        $entityState->available_transitions = $availableTransitions;

        return (new EntityStateResource($entityState))->response();
    }

    /**
     * Execute a transition on an entity.
     */
    public function executeTransition(
        ExecuteTransitionRequest $request,
        string $entityType,
        string $entityId
    ): JsonResponse {
        $entity = $this->resolveEntity($entityType, $entityId);

        $entityState = $entity->pipelineEntityState()->first();
        if (! $entityState) {
            throw ApiErrorException::translated(
                404,
                'entity_state.state_not_found',
                'entity_state_api.state_not_found',
            );
        }

        $transition = PipelineTransition::findOrFail($request->validated('transition_id'));

        // Users reaching this endpoint via a document module permission (not `pipeline`)
        // may only run transitions that declare an explicit required_permission.
        $hasPipelinePermission = auth()->user()?->employee?->hasPermission('pipeline') ?? false;
        if (! $hasPipelinePermission && ! $transition->required_permission) {
            throw ApiErrorException::translated(
                403,
                'entity_state.transition_forbidden',
                'approval.transition_forbidden',
            );
        }

        $updatedState = $this->executeTransitionAction->execute(
            $entityState,
            $transition,
            $entity,
            $request->validated('comment'),
            $request->validated('metadata') ?? []
        );

        return response()->json([
            'message' => __('entity_state_api.transition_executed'),
            'data' => new EntityStateResource($updatedState),
        ]);
    }

    /**
     * Get the state transition timeline logs.
     */
    public function getTimeline(string $entityType, string $entityId): JsonResponse
    {
        $entity = $this->resolveEntity($entityType, $entityId);

        if (! method_exists($entity, 'pipelineStateLogs')) {
            abort(400, "Entity type {$entityType} does not support pipelines.");
        }

        $logs = $entity->pipelineStateLogs()
            ->with(['fromState', 'toState', 'transition', 'performedBy'])
            ->paginate(15);

        return StateTimelineResource::collection($logs)->response();
    }

    /**
     * Helper to resolve entity instance from type and id
     */
    protected function resolveEntity(string $entityType, int|string $entityId)
    {
        // Allowlist eksplisit model pipeline; tidak ada resolusi dinamis dari input URL (CWE-470).
        $modelClass = ((array) config('pipelines.entity_types', []))[$entityType] ?? null;

        if (! is_string($modelClass) || ! class_exists($modelClass)) {
            abort(404, "Unknown entity type: {$entityType}");
        }

        $modelInstance = app($modelClass);

        // Model ber-ULID: binding sudah menangani fallback numerik (config ulid.numeric_route_fallback);
        // jangan di-bypass dengan find() agar fallback=false menghasilkan 404.
        $usesPublicUlid = in_array(HasPublicUlid::class, class_uses_recursive($modelClass), true)
            || $modelInstance->getRouteKeyName() === 'ulid';

        $entity = $usesPublicUlid
            ? $modelInstance->resolveRouteBinding($entityId)
            : ($modelInstance->resolveRouteBinding($entityId) ?? $modelInstance->find($entityId));

        if (! $entity) {
            throw ApiErrorException::translated(
                404,
                'entity_state.entity_not_found',
                'entity_state_api.entity_not_found',
            );
        }

        return $entity;
    }
}
