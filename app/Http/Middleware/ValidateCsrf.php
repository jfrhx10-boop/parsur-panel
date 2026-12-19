<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;

/**
 * Igual que la comprobación CSRF de Laravel, salvo para las peticiones internas que lanza
 * el conector de Claude (McpController). Esa marca es un atributo del propio servidor:
 * una petición que llega de fuera no puede traerla.
 */
class ValidateCsrf extends ValidateCsrfToken
{
    public function handle($request, Closure $next)
    {
        if ($request instanceof Request && $request->attributes->get('mcp_internal') === true) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }
}
