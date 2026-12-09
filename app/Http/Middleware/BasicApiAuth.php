<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class BasicApiAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::check()) {
            $failed = Auth::onceBasic();

            if ($failed !== null) {
                return response()->json(
                    ['message' => 'Invalid credentials.'],
                    401,
                    ['WWW-Authenticate' => 'Basic'],
                );
            }
        }

        return $next($request);
    }
}
