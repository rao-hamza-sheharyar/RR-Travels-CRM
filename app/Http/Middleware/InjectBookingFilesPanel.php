<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class InjectBookingFilesPanel
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || $request->is('api/*')) {
            return $response;
        }

        $contentType = strtolower((string) $response->headers->get('Content-Type'));
        $content = $response->getContent();

        if (! str_contains($contentType, 'text/html') || ! is_string($content) || ! str_contains($content, '</head>')) {
            return $response;
        }

        $script = '<script defer src="/js/booking-files-panel-v1.js?v=20260718-2"></script>';
        if (! str_contains($content, $script)) {
            $response->setContent(str_replace('</head>', $script.'</head>', $content));
        }

        return $response;
    }
}
