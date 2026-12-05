<?php
declare(strict_types=1);

namespace Pratyangi\Auth;

use Pratyangi\Http\ApiException;
use Pratyangi\Http\Context;
use Pratyangi\Http\RateLimiter;
use Pratyangi\Http\Request;
use Pratyangi\Http\Response;

/** The account routes. JSON shapes are exactly the Node API's. */
final class AuthController
{
    public const COOKIE = 'pf_session';

    /**
     * @param \Closure():OtpService $otp builds the mobile sign-in service on first use (503 when mobile sign-in is not set up)
     * @param \Closure():AccountService $account builds the verify / link / reset service on first use (503 when codes are not set up)
     */
    public function __construct(
        private AuthService $auth,
        private bool $secureCookie,
        private ?\Closure $otp = null,
        private ?\Closure $account = null,
        private ?RateLimiter $limiter = null,
        private ?\Pratyangi\Support\Logger $logger = null,
        private ?GoogleVerifier $google = null,
        private ?TermsRepo $terms = null,
    ) {
    }

    /** FIX1: Secure on every https request, and always in production (not only there). */
    private function secure(Request $request): bool
    {
        return $this->secureCookie || $request->https;
    }

    /** FIX1: what a new account accepted (Terms + Privacy version, 18+). Shortcut: written after the account exists, not in its transaction; a failure is logged, the account stays. */
    private function recordAcceptance(int $customerId, Context $context, string $method = 'email'): void
    {
        try {
            $this->terms?->record($customerId, $context->clientIp(), $method);
        } catch (\Throwable $e) {
            $this->logger?->exception('could not record the terms acceptance', $e, 'error');
        }
    }

    private function otp(): OtpService
    {
        if ($this->otp === null) {
            throw ApiException::unavailable('Mobile sign-in is not set up yet. Please sign in with your email.');
        }
        return ($this->otp)();
    }

    private function account(): AccountService
    {
        if ($this->account === null) {
            throw ApiException::unavailable('Codes are not set up yet. Please try again later.');
        }
        return ($this->account)();
    }

    /** The signed-in customer's id, or 401. */
    private function customerId(Context $context): int
    {
        $row = $context->customer();
        if ($row === null) {
            throw ApiException::unauthorized();
        }
        return (int) $row['id'];
    }

    public function signup(Request $request, Context $context): Response
    {
        $input = Validator::signup($request->jsonBody());
        Validator::requireConsent($request->jsonBody());
        $started = $this->auth->signUp($input, $request->header('user-agent'));
        $this->recordAcceptance((int) $started['customer']['id'], $context);
        // signed in at once; the email code is asked only for forgot password, change email and before the first order
        return Response::json(['user' => $started['customer']], 201)
            ->setCookie(self::COOKIE, $started['token'], (int) $started['expiresAt'], $this->secure($request));
    }

    /** POST /auth/google {credential}: 200 + cookie, an existing email signs in (and is linked), a new one is created. */
    public function google(Request $request, Context $context): Response
    {
        if ($this->google === null) {
            throw ApiException::unavailable('Google sign-in is not set up on the server yet.');
        }
        $input = Validator::googleCredential($request->jsonBody());
        $consented = true;
        try {
            Validator::requireConsent($request->jsonBody());
        } catch (ApiException) {
            $consented = false; // fine for an existing account; only a new one needs the two boxes (googleSignIn refuses it)
        }
        $started = $this->auth->googleSignIn($this->google->verify($input['credential']), $request->header('user-agent'), $consented);
        if ($started['created']) {
            $this->recordAcceptance((int) $started['customer']['id'], $context, 'google');
        }
        return Response::json(['user' => $started['customer']])
            ->setCookie(self::COOKIE, $started['token'], (int) $started['expiresAt'], $this->secure($request));
    }

    public function login(Request $request, Context $context): Response
    {
        $input = Validator::login($request->jsonBody());
        // per email address as well as per client address, counted for every address so the count says nothing about accounts
        $context->secondary(fn (Context $c) => $this->limiter?->consumeSubject('login_email', $input['email'], $c));
        $started = $this->auth->signIn($input, $request->header('user-agent'));
        return Response::json(['user' => $started['customer']])
            ->setCookie(self::COOKIE, $started['token'], (int) $started['expiresAt'], $this->secure($request));
    }

    /** PHP-only: sends a one-time code by SMS: purpose 'login' (known numbers only, else 404) or 'signup' (new numbers only, else 409). */
    public function otpRequest(Request $request, Context $context, string $purpose = 'login'): Response
    {
        $input = Validator::otpRequest($request->jsonBody());
        try {
            $otp = $this->otp();
        } catch (ApiException $e) {
            if ($e->status === 503) {
                $this->logger?->channel('auth')->warn('otp request rejected', [
                    'channel' => 'mobile',
                    'reason' => 'gateway_failure',
                    'mobile' => Mobile::mask($input['mobile']),
                    'outcome' => 'rejected',
                ]);
            }
            throw $e;
        }
        return Response::json($otp->request($input['mobile'], $context->clientIp(), $context, $purpose));
    }

    /** PHP-only ("Forgot email or mobile?"): the same answer for every number. */
    public function helpSms(Request $request, Context $context): Response
    {
        $input = Validator::otpRequest($request->jsonBody());
        $this->otp()->sendEmailHint($input['mobile'], $context);
        return Response::json(['message' => "If this number has an account, we've sent an SMS."]);
    }

    /** PHP-only: 'login' signs the account in and never creates one; 'signup' creates it (no name, no email asked) and signs in. */
    public function otpVerify(Request $request, Context $context, string $purpose = 'login'): Response
    {
        $input = Validator::otpVerify($request->jsonBody()); // first: a malformed body gets the one refusal whatever the settings are
        $name = null;
        if ($purpose === 'signup') {
            Validator::requireConsent($request->jsonBody()); // before the code is used up
            // SF3: a mobile sign-up names the account (2 to 60 characters), checked before the code is used up
            [$name, $nameError] = Validator::name(($request->jsonBody() ?? [])['name'] ?? null);
            if ($nameError === null && \Pratyangi\Support\Text::length((string) $name) > 60) {
                $nameError = 'That name is too long (60 characters at most).';
            }
            if ($nameError !== null) {
                // the same refusal as a wrong code (every verify failure looks alike); the form checks the name first and says why
                throw ApiException::badRequest(Validator::OTP_INVALID);
            }
        }
        $result = $this->otp()->verify($input, $request->header('user-agent'), $purpose, $name);
        if ($result['created']) {
            $this->recordAcceptance((int) $result['customer']['id'], $context, 'mobile');
        }
        return Response::json(['user' => $result['customer']], $result['created'] ? 201 : 200)
            ->setCookie(self::COOKIE, $result['token'], (int) $result['expiresAt'], $this->secure($request));
    }

    /** Works with or without a cookie; always clears it. */
    public function logout(Request $request, Context $context): Response
    {
        $this->auth->signOut($request->cookie(self::COOKIE));
        return Response::noContent()->setCookie(self::COOKIE, '', 0, $this->secure($request));
    }

    public function me(Request $request, Context $context): Response
    {
        $row = $context->customer();
        if ($row === null) {
            throw ApiException::unauthorized();
        }
        return Response::json(['user' => PublicCustomer::fromRow($row)]);
    }

    /** The old link ({token}, no sign-in needed) or, for the signed-in customer, the 6-digit code ({code}). */
    public function verifyEmail(Request $request, Context $context): Response
    {
        $body = $request->jsonBody();
        if (is_array($body) && is_string($body['token'] ?? null) && $body['token'] !== '') {
            $input = Validator::verifyEmail($body);
            return Response::json(['customer' => $this->auth->verifyEmail($input['token'])]);
        }
        $customerId = $this->customerId($context);
        $input = Validator::codeOnly($body);
        return Response::json(['customer' => $this->account()->verifyEmail($customerId, $input['code'])]);
    }

    /** Sends the signed-in customer's own, unverified email a new 6-digit code. */
    public function resend(Request $request, Context $context): Response
    {
        $result = $this->account()->requestEmailVerify($this->customerId($context), $context->clientIp(), $context);
        if (isset($result['alreadyVerified'])) {
            return Response::json(['message' => 'Your email is already verified.']);
        }
        return Response::json(['message' => 'We have sent a new 6-digit code to your email.'] + $result);
    }

    /** PHP-only: a code to add a mobile number to the signed-in account. */
    public function mobileRequest(Request $request, Context $context): Response
    {
        $customerId = $this->customerId($context);
        $input = Validator::otpRequest($request->jsonBody());
        return Response::json($this->account()->requestMobileLink($customerId, $input['mobile'], $context->clientIp(), $context));
    }

    /** PHP-only: stores the number on the signed-in account once the code is right. */
    public function mobileVerify(Request $request, Context $context): Response
    {
        $customerId = $this->customerId($context);
        $input = Validator::mobileCode($request->jsonBody());
        return Response::json(['user' => $this->account()->verifyMobileLink($customerId, $input['mobile'], $input['code'])]);
    }

    /** PHP-only: a code to add an email address to the signed-in account. */
    public function emailLinkRequest(Request $request, Context $context): Response
    {
        $customerId = $this->customerId($context);
        $input = Validator::emailOnly($request->jsonBody());
        return Response::json($this->account()->requestEmailLink($customerId, $input['email'], $context->clientIp(), $context));
    }

    /** PHP-only: stores the email address on the signed-in account (verified) once the code is right. */
    public function emailLinkVerify(Request $request, Context $context): Response
    {
        $customerId = $this->customerId($context);
        $input = Validator::emailCode($request->jsonBody());
        return Response::json(['user' => $this->account()->verifyEmailLink($customerId, $input['email'], $input['code'])]);
    }

    /** PHP-only: the name of an account that has none (a mobile sign-up asks for none). */
    public function profileName(Request $request, Context $context): Response
    {
        $customerId = $this->customerId($context);
        $input = Validator::profileName($request->jsonBody());
        return Response::json(['user' => $this->account()->setName($customerId, $input['name'])]);
    }

    /** UI8-F: POST /auth/profile/photo, the raw JPEG/PNG bytes (the browser sends its cropped canvas); answers the new photo address. */
    public function profilePhoto(Request $request, Context $context): Response
    {
        $customerId = $this->customerId($context);
        $photos = \Pratyangi\Views\ShopInfo::photos() ?? throw new \RuntimeException('no photo store');
        if ($request->bodyTruncated) {
            throw new \Pratyangi\Http\ApiException(413, 'Choose a JPG or PNG photo up to 5 MB.', errorCode: 'PHOTO_TOO_BIG');
        }
        $photos->save($customerId, $request->rawBody);
        return Response::json(['photo' => $photos->url($customerId)])->setHeader('Cache-Control', 'no-store');
    }

    /** UI8-F: DELETE /auth/profile/photo, removes the uploaded photo (a missing one is fine). */
    public function profilePhotoRemove(Request $request, Context $context): Response
    {
        $customerId = $this->customerId($context);
        \Pratyangi\Views\ShopInfo::photos()?->remove($customerId);
        return Response::noContent();
    }

    public function forgot(Request $request, Context $context): Response
    {
        $input = Validator::forgot($request->jsonBody());
        $this->account()->requestReset($input['channel'], $input['target'], $context->clientIp(), $context);
        return Response::json(['message' => $input['channel'] === 'mobile'
            ? 'If an account matches, we have sent a 6-digit code by SMS.'
            : 'If an account matches, we have emailed a 6-digit code.']);
    }

    public function reset(Request $request, Context $context): Response
    {
        $input = Validator::reset($request->jsonBody());
        // after the form checks, so a rejected form does not use one of the 5 tries (the route has no bucket of its own)
        $this->limiter?->consume('reset', $context->clientIp(), $context);
        $this->account()->reset($input['channel'], $input['target'], $input['code'], $input['password']);
        return Response::noContent();
    }
}
