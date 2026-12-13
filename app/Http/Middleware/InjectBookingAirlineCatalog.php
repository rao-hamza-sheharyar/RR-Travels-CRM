<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class InjectBookingAirlineCatalog
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || $request->is('api/*') || $request->is('webhooks/*')) {
            return $response;
        }

        $contentType = strtolower((string) $response->headers->get('Content-Type'));
        $content = $response->getContent();

        if ($response->getStatusCode() >= 400
            || ! str_contains($contentType, 'text/html')
            || ! is_string($content)
            || ! str_contains($content, '</head>')) {
            return $response;
        }

        $script = '<script defer src="/js/booking-airline-catalog-v1.js?v=20260723-1"></script>';
        if (! str_contains($content, 'booking-airline-catalog-v1.js')) {
            $response->setContent(str_replace('</head>', $script.'</head>', $content));
            $response->headers->remove('Content-Length');
        }

        return $response;
    }
}
