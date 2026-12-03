<?php

namespace App\Http\Middleware;

use App\Models\Share;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;
use Symfony\Component\HttpFoundation\Response;

class HandleGuestShareMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $slug = $request->route('slug') ?? $request->input('slug');
        if (!$slug) {
            return redirect()->route('rejected');
        }
        $share = Share::whereBySlug($slug)->first();

        if (!$share || !$share->enabled || ($share->expiry && $share->created_at->addDays($share->expiry)->lt(now()))) {
            return redirect()->route('login', ['slug' => $slug]);
        }
        if ($this->isNeedsPassword($share, $slug)) {
            return redirect()->route('shared.password', ['slug' => $slug]);
        }
        Session::put("share_id", $share->id);
        return $next($request);
    }

    public function isNeedsPassword($share, mixed $slug): bool
    {
        return $share->password && Session::get("shared_{$slug}_authenticated") !== self::unlockToken($share);
    }

    // Binds an unlock to this share row and its current password, so a recreated slug needs the password again.
    public static function unlockToken(Share $share): string
    {
        return sha1($share->id . '|' . $share->password);
    }
}
