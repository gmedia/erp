<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiErrorException;
use App\Support\Access\EntityStatePermissionEvaluator;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckEntityStatePermission
{
    public function __construct(
        private readonly EntityStatePermissionEvaluator $evaluator,
    ) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $entityType = (string) $request->route('entityType');

        if (! $this->evaluator->canAccess($request->user(), $entityType)) {
            throw ApiErrorException::translated(
                403,
                'permission.denied',
                'You do not have permission to perform this action.',
            );
        }

        return $next($request);
    }
}
