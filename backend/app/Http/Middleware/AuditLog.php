<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class AuditLog
{
    /**
     * Record sensitive API operations in audit_logs (wired into the `api`
     * middleware group). Auditing must never break the request itself, so
     * failures are logged and swallowed.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $sensitiveActions = [
            'POST' => ['/auth/login', '/auth/register', '/auth/logout', '/auth/password/reset', '/auth/password/change', '/admissions/applications', '/payments', '/admin/refunds', '/admin/users'],
            'PUT' => ['/admin/settings'],
            'PATCH' => ['/admissions/applications', '/admin/students', '/admin/teachers'],
            'DELETE' => ['/admin/students', '/admin/teachers'],
        ];

        $method = $request->method();
        $path = $request->path();

        if (!isset($sensitiveActions[$method])) {
            return $response;
        }

        foreach ($sensitiveActions[$method] as $action) {
            if (str_contains($path, $action)) {
                try {
                    \App\Models\AuditLog::create([
                        'user_id' => $request->user()?->id,
                        'action' => substr(strtolower($method) . '.' . str_replace('/', '.', $path), 0, 255),
                        'ip_address' => $request->ip(),
                        'user_agent' => $request->userAgent(),
                    ]);
                } catch (\Throwable $e) {
                    Log::warning('Audit log write failed', ['error' => $e->getMessage()]);
                }
                break;
            }
        }

        return $response;
    }
}
