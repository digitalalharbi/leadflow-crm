<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Mail\OutboundEmail;
use App\Domain\Mail\SenderDomainCheck;
use App\Http\Controllers\Controller;
use App\Models\MessageTemplate;
use App\Services\AuditLogger;
use App\Services\Email\EmailManager;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Where this workspace's mail leaves from and whether it is trusted, and a safe way to try it. */
class MessageSenderController extends Controller
{
    public function domain(Request $request, SenderDomainCheck $check)
    {
        $tenant = app(TenantContext::class)->get() ?? $request->user()->tenant;

        return ApiResponse::success($check->check($tenant?->branding?->company_name ?: $tenant?->name));
    }

    /**
     * Sends one short message to the signed-in person's own address and to nobody else. There is no recipient input: a
     * lead can never be reached from here. With the demo provider nothing leaves, and the answer says so.
     */
    public function testSend(Request $request, EmailManager $mail)
    {
        $this->authorize('create', MessageTemplate::class);
        $user = $request->user();

        if (blank($user->email)) {
            return ApiResponse::error('no_own_address', null, 422);
        }

        $tenant = app(TenantContext::class)->get() ?? $user->tenant;
        $company = $tenant?->branding?->company_name ?: $tenant?->name;
        $from = $mail->from($mail->integration(), $company);
        $simulated = $mail->provider() === 'mock';

        $result = $mail->door($mail->integration())->send(new OutboundEmail(
            $user->email, $user->name, '[تجربة إرسال] '.$company, '<p dir="rtl">رسالة تجربة من '.e($company).'. إذا وصلتك فالإرسال يعمل.</p>',
            'رسالة تجربة من '.$company.'. إذا وصلتك فالإرسال يعمل.',
            $from['address'], $from['name'], Str::uuid()->toString(), ['kind' => 'delivery_test'],
        ));

        app(AuditLogger::class)->log('messaging.test_send', $user, null, ['ok' => $result->ok]);

        return $result->ok
            ? ApiResponse::success(['sent_to' => $user->email, 'from' => $from['address'], 'simulated' => $simulated])
            : ApiResponse::error(Str::limit((string) $result->error, 200), null, 422);
    }
}
