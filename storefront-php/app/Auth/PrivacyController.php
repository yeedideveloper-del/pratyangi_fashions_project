<?php
declare(strict_types=1);

namespace Pratyangi\Auth;

use Pratyangi\Http\ApiException;
use Pratyangi\Http\Context;
use Pratyangi\Http\Request;
use Pratyangi\Http\Response;

/** FIX1: GET /account/export (my data as a JSON file), POST /account/delete/request (code to my email), POST /account/delete/confirm {code}. */
final class PrivacyController
{
    /** @param \Closure():PrivacyService $service built on first use (503 when codes are not set up) */
    public function __construct(private \Closure $service, private bool $secureCookie)
    {
    }

    public function export(Request $request, Context $context): Response
    {
        $data = ($this->service)()->export($this->customerId($context));
        return Response::json($data)
            ->setHeader('Content-Disposition', 'attachment; filename="pratyangi-my-data.json"')
            ->setHeader('Cache-Control', 'no-store');
    }

    public function deleteRequest(Request $request, Context $context): Response
    {
        return Response::json(($this->service)()->requestDelete($this->customerId($context), $context->clientIp(), $context));
    }

    public function deleteConfirm(Request $request, Context $context): Response
    {
        $input = Validator::codeOnly($request->jsonBody());
        ($this->service)()->confirmDelete($this->customerId($context), $input['code']);
        return Response::noContent()->setCookie(AuthController::COOKIE, '', 0, $this->secureCookie || $request->https);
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
