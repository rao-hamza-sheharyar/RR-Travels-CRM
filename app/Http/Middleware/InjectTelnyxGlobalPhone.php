<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class InjectTelnyxGlobalPhone
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! (bool) config('telnyx.contact_center.global_phone_enabled')
            || ! $this->isCrmHtmlResponse($request, $response)) {
            return $response;
        }

        $content = (string) $response->getContent();
        if ($content === '' || str_contains($content, 'telnyx-webrtc-bootstrap.js')) {
            return $response;
        }

        $sdkUrl = htmlspecialchars(
            (string) config('telnyx.contact_center.webrtc_sdk_url'),
            ENT_QUOTES,
            'UTF-8',
        );
        $sdkFallbackUrl = htmlspecialchars(
            (string) config('telnyx.contact_center.webrtc_sdk_fallback_url'),
            ENT_QUOTES,
            'UTF-8',
        );
        $version = rawurlencode((string) config('app.asset_version', '20260723'));
        $phoneSrc = '/js/telnyx-global-phone.js?v='.$version;
        $headAssets = '<link rel="stylesheet" href="/css/telnyx-global-phone.css?v='.$version.'">';
        $csrfRecovery = '<script defer src="/js/telnyx-csrf-recovery.js?v='.$version.'"></script>';
        $phoneBootstrap = '<script defer src="/js/telnyx-webrtc-bootstrap.js?v='.$version.'"'
            .' data-telnyx-sdk-primary="'.$sdkUrl.'"'
            .' data-telnyx-sdk-fallback="'.$sdkFallbackUrl.'"'
            .' data-telnyx-phone-src="'.$phoneSrc.'"></script>';
        $bodyAssets = $csrfRecovery.$phoneBootstrap;

        if (str_contains($content, '</head>')) {
            $content = str_replace('</head>', $headAssets.'</head>', $content);
        }
        if (str_contains($content, '</body>')) {
            $content = str_replace('</body>', $bodyAssets.'</body>', $content);
        }

        $response->setContent($content);
        $response->headers->remove('Content-Length');

        return $response;
    }

    private function isCrmHtmlResponse(Request $request, Response $response): bool
    {
        if ($request->is('agent-phone') || $request->is('api/*') || $request->is('webhooks/*')) {
            return false;
        }

        $path = trim($request->path(), '/');
        $isCrmPath = $path === ''
            || $path === 'login'
            || $path === 'finance/login'
            || str_starts_with($path, 'finance/');

        if (! $isCrmPath || $response->getStatusCode() >= 400) {
            return false;
        }

        return str_contains(strtolower((string) $response->headers->get('Content-Type')), 'text/html');
    }
}
