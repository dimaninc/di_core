<?php

namespace diCore\Tests\Controller;

use diCore\Base\Exception\HttpException;
use diCore\Controller\Payment;
use PHPUnit\Framework\TestCase;

class TestablePaymentRedirect extends Payment
{
    public function __construct()
    {
        // No parent constructor: it checks the payment config of a project.
    }

    public function amountForRedirect()
    {
        return $this->getAmountForRedirect();
    }
}

class TestableLegacyPaymentRedirect extends TestablePaymentRedirect
{
    const REDIRECT_AMOUNT_FROM_REQUEST = true;
}

/**
 * A payment start must not take its amount from the request unless a project
 * opts back in: the payer would pay any price the URL names.
 */
class PaymentRedirectAmountTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_GET['amount']);
    }

    public function testStartWithAmountInRequestIsRefused(): void
    {
        $c = new TestablePaymentRedirect();
        $c->setParamsAr(['robokassa', 'card', 1, 1]);
        $_GET['amount'] = '1';

        try {
            $c->redirectAction();
            $this->fail('A payment started on the amount from the request');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getCode());
        }
    }

    public function testOptInKeepsTheRequestAmount(): void
    {
        $_GET['amount'] = '150';

        $this->assertEquals(150, (new TestableLegacyPaymentRedirect())->amountForRedirect());
    }
}
