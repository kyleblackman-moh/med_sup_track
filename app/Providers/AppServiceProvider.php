<?php

namespace App\Providers;

use App\Accounts\KnownDevices;
use App\Documents\Scanning\ClamdScanner;
use App\Documents\Scanning\EicarDevScanner;
use App\Documents\Scanning\Scanner;
use App\Models\Document;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Notifications\NotificationSubscriber;
use App\Policies\CasePolicy;
use App\Policies\DocumentPolicy;
use App\Policies\UserPolicy;
use App\Support\AuthEventAuditor;
use App\Support\MfaEnforcement;
use App\Support\MfaEventAuditor;
use App\Support\OperationsEventAuditor;
use App\Support\RateLimits;
use App\Support\SlowRequests;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\NotPwnedVerifier;
use Illuminate\Validation\Rules\Password;
use InvalidArgumentException;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(SlowRequests::class);

        // Malware scanner, chosen by config; an unknown value fails loudly.
        $this->app->bind(Scanner::class, fn () => match (config('documents.scanner')) {
            'clamd' => new ClamdScanner(
                (string) config('documents.clamd.host'),
                (int) config('documents.clamd.port'),
                (int) config('documents.clamd.connect_timeout'),
                (int) config('documents.clamd.read_timeout'),
            ),
            'eicar_dev' => new EicarDevScanner,
            default => throw new InvalidArgumentException('Unknown documents.scanner: '.var_export(config('documents.scanner'), true)),
        });

        // IT-ADMIN: the breached-password check (activation) waits seconds, not
        // Laravel's default 30, on a server without internet; it then fails open.
        // extend(), not singleton(): ValidationServiceProvider is deferred and would replace a binding.
        $this->app->extend(UncompromisedVerifier::class, fn ($verifier, $app) => new NotPwnedVerifier(
            $app[HttpFactory::class],
            (int) config('admin.passwords.breached_timeout_seconds', 5),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Speed stage 3: adds up the time spent in the database (times only, never the SQL).
        DB::listen(fn ($query) => $this->app->make(SlowRequests::class)->query($query));

        // Password policy (spec 8.1). No ->uncompromised(): it calls an external
        // service (Have I Been Pwned) that the server may not be able to reach.
        Password::defaults(fn () => Password::min(12)->mixedCase()->numbers());

        // Audit auth events. Registered here once; see AuthEventAuditor for why it
        // is not in app/Listeners.
        Event::subscribe(AuthEventAuditor::class);
        // Kyle, 2026-12-16: an email when an account is signed in to from a new device.
        Event::listen(Login::class, [KnownDevices::class, 'onLogin']);

        // MFA-1: audit the two-factor challenge; refuse to boot with MFA off outside local.
        Event::subscribe(MfaEventAuditor::class);
        // Final review, 2026-12-14: a correct authenticator code takes back the
        // password step's count in the failed-sign-in limiter.
        Event::listen(ValidTwoFactorAuthenticationCodeProvided::class, fn (ValidTwoFactorAuthenticationCodeProvided $e) => RateLimits::forgiveLoginStep(request(), $e->user));
        MfaEnforcement::assertAllowed((string) $this->app->environment(), MfaEnforcement::enforced());

        // NOTIF-1: the one place emails are hooked in (queued, after commit).
        Event::subscribe(NotificationSubscriber::class);

        // IT-ADMIN: email send failures, for the IT health page (mail.send_failed).
        Event::subscribe(OperationsEventAuditor::class);

        // SEC-1: the named rate limiters (login, password-reset, activation, create-request, uploads).
        RateLimits::register();

        // Named CasePolicy, not ProcurementCasePolicy, so auto-discovery would miss it.
        Gate::policy(ProcurementCase::class, CasePolicy::class);
        Gate::policy(Document::class, DocumentPolicy::class);
        Gate::policy(User::class, UserPolicy::class); // ADMIN-1: Admin > Users
    }
}
