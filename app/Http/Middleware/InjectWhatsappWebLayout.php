<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class InjectWhatsappWebLayout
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

        $assets = '<link rel="stylesheet" href="/css/whatsapp-web-layout-v1.css?v=20260723-3">'
            .'<script defer src="/js/whatsapp-web-layout-v1.js?v=20260723-3"></script>';

        if (! str_contains($content, 'whatsapp-web-layout-v1.css')) {
            $response->setContent(str_replace('</head>', $assets.'</head>', $content));
            $response->headers->remove('Content-Length');
        }

        return $response;
    }
}
