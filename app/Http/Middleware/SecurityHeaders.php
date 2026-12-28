<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// ══════════════════════════════════════════════════════════════════
//  Vero Clinics — SecurityHeaders
//
//  Adds the standard "browser protection" headers to every page:
//    · X-Frame-Options          – no other website may show a Vero page
//                                 inside its own frame (click-jacking)
//    · X-Content-Type-Options   – the browser may not guess a file's type
//    · Referrer-Policy          – patient/invoice addresses are not sent
//                                 to other websites when a link is followed
//    · Permissions-Policy       – camera, microphone, location, payment
//                                 are switched off for the whole app
//    · Strict-Transport-Security – only over https, tells the browser to
//                                 always use https for this site
//
//  Not added yet (needs a trial period because Vue/Inertia use inline
//  styles): Content-Security-Policy. Listed as a later hardening step.
// ══════════════════════════════════════════════════════════════════
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');

        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }
}
