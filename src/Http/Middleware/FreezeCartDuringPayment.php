<?php

namespace Lunar\Storefront\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Lunar\Core\Facades\CartSession;
use Lunar\Storefront\Contracts\CartPaymentGuard;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses to change the session's cart while its payment is in flight, so
 * the basket cannot drift from what the checkout is charging for. Inertia
 * and web requests go back with an error on `cart`; JSON requests get a 409.
 *
 * Applied to the storefront's cart routes (RouteRegistrar::cartRoutes()).
 */
class FreezeCartDuringPayment
{
    public const MESSAGE = "Your basket can't be changed while a payment is in progress. Finish or cancel the payment first.";

    public function __construct(private readonly CartPaymentGuard $guard) {}

    public function handle(Request $request, Closure $next): Response
    {
        $cart = CartSession::current(calculate: false);

        if ($cart !== null && $this->guard->inPayment($cart)) {
            if ($request->expectsJson()) {
                return response()->json(['message' => self::MESSAGE], Response::HTTP_CONFLICT);
            }

            throw ValidationException::withMessages(['cart' => self::MESSAGE]);
        }

        return $next($request);
    }
}
