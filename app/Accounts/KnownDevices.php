<?php

namespace App\Accounts;

use App\Models\User;
use App\Notifications\NewDeviceSignIn;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Kyle, 2026-12-16: an email when someone signs in to an account from a device
 * (a browser) it has not been used on before.
 *
 * The browser remembers which accounts have signed in on it, in a cookie only
 * this app can write (Laravel encrypts and signs it) and no script can read.
 * A cleared, private or other browser is a new device. Acting as a user
 * (UserSwitch) is not a sign-in, so it sends nothing.
 *
 * Runs on every sign-in and never stops one.
 */
final class KnownDevices
{
    public const COOKIE = 'known_device';

    /** Browsers keep a cookie for 400 days at most; each sign-in starts it again. */
    private const MINUTES = 400 * 24 * 60;

    /** A shared computer: the most recent accounts. */
    private const MOST = 20;

    public function __construct(private readonly Request $request) {}

    public function onLogin(Login $event): void
    {
        $user = $event->user;
        if (! $user instanceof User) {
            return;
        }

        try {
            $id = (int) $user->getKey();
            $known = self::read($this->request->cookie(self::COOKIE));
            $isNew = ! in_array($id, $known, true);

            $ids = array_slice([$id, ...array_values(array_diff($known, [$id]))], 0, self::MOST);
            Cookie::queue(Cookie::make(self::COOKIE, implode('.', $ids), self::MINUTES, httpOnly: true, sameSite: 'lax'));

            if ($isNew) {
                $user->notify(new NewDeviceSignIn($id, CarbonImmutable::now('UTC'), self::describe((string) $this->request->userAgent())));
            }
        } catch (Throwable $e) {
            Log::error('New device check failed', ['user_id' => $user->getKey(), 'exception' => $e::class]);
        }
    }

    /** @return list<int> */
    private static function read(mixed $cookie): array
    {
        return is_string($cookie) && preg_match('/^\d+(\.\d+)*$/', $cookie) === 1 ? array_map(intval(...), explode('.', $cookie)) : [];
    }

    /** "Chrome on Windows", in our own words only: what the browser sends is never copied into the email. */
    public static function describe(string $agent): string
    {
        $first = function (array $names) use ($agent): ?string {
            foreach ($names as $sign => $name) {
                if (str_contains($agent, $sign)) {
                    return $name;
                }
            }

            return null;
        };

        // Order matters: Edge and Opera also say Chrome, Chrome also says Safari, an iPhone also says Mac OS X.
        $browser = $first(['Edg' => 'Edge', 'OPR/' => 'Opera', 'Firefox/' => 'Firefox', 'FxiOS' => 'Firefox', 'CriOS' => 'Chrome', 'Chrome/' => 'Chrome', 'Safari/' => 'Safari']);
        $system = $first(['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows', 'Mac OS X' => 'Mac', 'Linux' => 'Linux']);

        return match (true) {
            $browser !== null && $system !== null => "{$browser} on {$system}",
            default => $browser ?? $system ?? 'An unknown browser',
        };
    }
}
