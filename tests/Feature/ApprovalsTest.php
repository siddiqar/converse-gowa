<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Approval;
use Laravel\Converse\ApprovalTool;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;

it('renders a numbered approval message instead of buttons', function (): void {
    Http::fake([
        'gowa.test/send/message' => Http::response([
            'code' => 'SUCCESS',
            'results' => ['message_id' => 'wamid.approval'],
        ]),
    ]);

    $approval = new Approval('approval-token', [
        new ApprovalTool(
            'call-1',
            'propose_update_rental_policy',
            ['preset' => 'streamlined'],
            'Mengubah kebijakan rental.',
        ),
    ]);

    $sent = gowaDriver()->requestApproval(
        new Thread('whatsapp', '0812-3456-7890', directMessage: true),
        $approval,
    );

    expect($sent->id())->toBe('wamid.approval');

    Http::assertSent(function (ClientRequest $request): bool {
        $message = (string) $request['message'];

        return str_contains($message, 'Persetujuan diperlukan')
            && str_contains($message, '*Tindakan:* Mengubah kebijakan rental.')
            && ! str_contains($message, 'propose_update_rental_policy')
            && str_contains($message, 'Preset: streamlined')
            && str_contains($message, 'Balas 1 untuk Setuju, 2 untuk Tolak.');
    });
});

it('reports an approval decision as a readable message', function (): void {
    Http::fake([
        'gowa.test/send/message' => Http::response([
            'code' => 'SUCCESS',
            'results' => ['message_id' => 'wamid.decision'],
        ]),
    ]);

    $approval = new Approval('approval-token', [
        new ApprovalTool('call-1', 'propose_update_rental_policy', [], 'Mengubah kebijakan rental.'),
    ]);

    gowaDriver()->resolveApproval(
        new Thread('whatsapp', '0812-3456-7890', directMessage: true),
        $approval,
        new SentMessage(new Thread('whatsapp', '0812-3456-7890', directMessage: true), 'wamid.approval'),
        ['call-1' => false],
    );

    Http::assertSent(fn (ClientRequest $request): bool => (string) $request['message'] === 'Ditolak: Mengubah kebijakan rental.');
});
