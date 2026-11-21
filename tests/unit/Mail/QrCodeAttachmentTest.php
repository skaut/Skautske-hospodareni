<?php

declare(strict_types=1);

namespace App\Model\Mail;

use App\Model\Common\Embeddable\AccountNumber;
use App\Model\Invoice\EmailTemplate as InvoiceEmailTemplate;
use App\Model\Invoice\Entity\Invoice;
use App\Model\Invoice\Enum\InvoicePaymentType;
use App\Model\Invoice\InvoiceMailingService;
use App\Model\Payment\EmailTemplate as PaymentEmailTemplate;
use App\Model\Payment\Mailing\Payment as MailPayment;
use App\Model\Payment\MailingService;
use App\Model\Payment\VariableSymbol;
use App\Model\Utils\MoneyFactory;
use Brick\Math\BigDecimal;
use Codeception\Test\Unit;
use DateTimeImmutable;
use Mockery as m;
use Nette\Mail\Message;
use ReflectionClass;
use ReflectionMethod;

final class QrCodeAttachmentTest extends Unit
{
    public function testInvoiceEmailAttachesQrCodeNextToInlineImage(): void
    {
        $invoice = m::mock(Invoice::class);
        $invoice->shouldReceive('getPaymentType')->andReturn(InvoicePaymentType::TRANSFER);
        $invoice->shouldReceive('getAccountNumber')->andReturn(AccountNumber::fromString('2300228890/2010'));
        $invoice->shouldReceive('getTotalAmount')->andReturn(BigDecimal::of('121.00'));
        $invoice->shouldReceive('getVariableSymbol')->andReturn(new VariableSymbol('123456'));
        $invoice->shouldReceive('getInvoiceNumber')->andReturn('2026-001');

        $mail = new Message();
        $cid = $this->invokePrivate(
            (new ReflectionClass(InvoiceMailingService::class))->newInstanceWithoutConstructor(),
            'addQrCodeInlineImage',
            [$mail, new InvoiceEmailTemplate('Subject', '%qrcode%'), $invoice],
        );

        $this->assertQrCodeInlineAndAttached($mail, $cid);
    }

    public function testPaymentEmailAttachesQrCodeNextToInlineImage(): void
    {
        $payment = new MailPayment('Zaplatit', MoneyFactory::fromDecimal('250'), [], new DateTimeImmutable('2026-12-01'), 123456, 308, 'poznámka');

        $mail = new Message();
        $cid = $this->invokePrivate(
            (new ReflectionClass(MailingService::class))->newInstanceWithoutConstructor(),
            'addQrCodeInlineImage',
            [$mail, new PaymentEmailTemplate('Subject', '%qrcode%'), $payment, '2300228890/2010'],
        );

        $this->assertQrCodeInlineAndAttached($mail, $cid);
    }

    protected function _after(): void
    {
        m::close();
    }

    /** Inline image (cid) stays in the body; the same PNG is also attached as a file. */
    private function assertQrCodeInlineAndAttached(Message $mail, ?string $cid): void
    {
        $this->assertNotNull($cid);

        $attachments = $mail->getAttachments();
        $this->assertCount(1, $attachments);
        $this->assertSame('attachment; filename="qr-platba.png"', $attachments[0]->getHeader('Content-Disposition'));
        $this->assertSame('image/png', $attachments[0]->getHeader('Content-Type'));
    }

    /** @param list<mixed> $args */
    private function invokePrivate(object $service, string $method, array $args): ?string
    {
        return (new ReflectionMethod($service, $method))->invokeArgs($service, $args);
    }
}
