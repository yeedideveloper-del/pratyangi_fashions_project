<?php
declare(strict_types=1);

namespace Pratyangi\Auth;

use Pratyangi\Http\ApiException;
use Pratyangi\Http\Context;
use Pratyangi\Http\Request;
use Pratyangi\Http\Response;

/** PHP-only (needs SMS_ENABLED=true): POST /api/v1/numbers/otp/request and /verify, a code to a delivery number. Body: {phone} and {phone, code}. */
final class NumberController
{
    /** SF9 $skipVerified: {check:true} (the address sheet) answers {verified:true} for a proved number; false with ORDER_OTP=always.
     *  Without check (the order flow) a fresh code is always sent, so cod/always order codes are unchanged. */
    /** SF14 $realSms: SMS_MODE=http; in log mode the answer says sent:false so the sheet never claims a code was sent. */
    public function __construct(private NumberVerification $numbers, private bool $skipVerified = false, private bool $realSms = true)
    {
    }

    public function request(Request $request, Context $context): Response
    {
        $input = Validator::otpRequest(self::asMobile($request->jsonBody()));
        if ($this->skipVerified && ($request->jsonBody()['check'] ?? false) === true && $this->numbers->isVerified($this->customerId($context), $input['mobile'])) { // SF9: already proved for this account: no SMS
            return Response::json(['verified' => true]);
        }
        return Response::json($this->numbers->request($this->customerId($context), $input['mobile'], $context->clientIp(), $context) + ['sent' => $this->realSms]);
    }

    public function verify(Request $request, Context $context): Response
    {
        $input = Validator::mobileCode(self::asMobile($request->jsonBody()));
        $this->numbers->verify($this->customerId($context), $input['mobile'], $input['code']);
        return Response::json(['verified' => true]);
    }

    /** The field is called phone in the address book and mobile in the older code routes. */
    private static function asMobile(array $body): array
    {
        if (isset($body['phone']) && !isset($body['mobile'])) {
            $body['mobile'] = $body['phone'];
            unset($body['phone']);
        }
        return $body;
    }

    private function customerId(Context $context): int
    {
        $row = $context->customer();
        if ($row === null) {
            throw ApiException::unauthorized();
        }
        return (int) $row['id'];
    }
}
