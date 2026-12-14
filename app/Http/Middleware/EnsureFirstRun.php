<?php

namespace App\Http\Middleware;

use App\Services\Users\UserManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * L'écran de création du compte administrateur n'existe que tant qu'aucun compte n'existe.
 */
class EnsureFirstRun
{
    public function __construct(private readonly UserManager $users) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->users->isFirstRun()) {
            return redirect()->route('login');
        }

        return $next($request);
    }
}
