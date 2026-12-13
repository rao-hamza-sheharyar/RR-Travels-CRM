<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class InjectFinanceInvoiceNavigationFix
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || ! $request->is('finance/*')) {
            return $response;
        }

        $contentType = strtolower((string) $response->headers->get('Content-Type'));
        $content = $response->getContent();

        if (! str_contains($contentType, 'text/html') || ! is_string($content) || ! str_contains($content, '</head>')) {
            return $response;
        }

        $scripts = [
            '<script src="/js/finance-ledger-suite-v1.js?v=20261009-v71b3"></script>',
            '<script src="/js/finance-client-bookings-rescue-v3.js"></script>',
            '<script src="/js/finance-invoice-navigation-v1.js"></script>',
        ];

        foreach ($scripts as $script) {
            if (! str_contains($content, $script)) {
                $content = str_replace('</head>', $script.'</head>', $content);
            }
        }

        $response->setContent($content);

        return $response;
    }
}
