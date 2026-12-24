<?php

use Billing\Nano;
use PHPUnit\Framework\TestCase;

final class NanoTest extends TestCase
{
    private const ADDRESS = 'nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3';

    private const SEND_A = '06B95C8A7EC4116E5BD907CD6DC65D310E065992A2E1D02F337D1A8308DEBC14';

    private const SEND_B = '1253D068B7E94F311B76444B5E3B94F6D163BFDE64EC143A554C279A389E6E50';

    protected function setUp(): void
    {
        parent::setUp();

        if (!class_exists(Nano::class)) {
            require_once MODULE_PATH . '/payments/nano/adm.settings.php';
        }
    }

    /** Nano with the database replaced by arrays and the node by a callback. */
    private function nano(array $history = [], mixed $receivable = '', array $used = [], array $waiting = []): Nano
    {
        $nano = new class extends Nano {
            public array $used = [];
            public array $waitingRows = [];
            public array $remembered = [];

            protected function hashUsed(string $hash): bool
            {
                return in_array($hash, $this->used, true);
            }

            protected function waitingInvoices(int $since): array
            {
                return array_values(array_filter($this->waitingRows, fn ($r) => $r['invoice_date_creat'] >= $since));
            }

            protected function rememberAmount(int $id, int $micro): void
            {
                $this->remembered[$id] = $micro;
            }

            protected static function paymentConfig(): array
            {
                return ['address' => 'nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3', 'hours' => 24];
            }
        };

        $nano->used = $used;
        $nano->waitingRows = $waiting;
        $nano->rpc = static function (array $request) use ($history, $receivable): array {
            return $request['action'] === 'account_history'
                ? ['account' => self::ADDRESS, 'history' => $history]
                : ['blocks' => $receivable];
        };

        return $nano;
    }

    private static function receive(string $sendHash, string $amount, int $time = 0, string $confirmed = 'true'): array
    {
        return [
            'type' => 'state',
            'subtype' => 'receive',
            'link' => $sendHash,
            'amount' => $amount,
            'local_timestamp' => (string) $time,
            'hash' => str_repeat('C', 64),
            'confirmed' => $confirmed,
        ];
    }

    public function testBlake2bMatchesSodiumAndTheRfcVector(): void
    {
        // RFC 7693 appendix A: BLAKE2b-512("abc")
        $this->assertSame(
            'ba80a53f981c4d0d6a2797b69f12f6e94c212f14685ac4b74b12bb6fdbffa2d1'
            . '7d87c5392aab792dc252d5de4533cc9518d38aa8dbf1925ab92386edd4009923',
            bin2hex(Nano::blake2b('abc', 64))
        );

        if (function_exists('sodium_crypto_generichash')) {
            foreach ([0, 1, 32, 127, 128] as $length) {
                $message = substr(str_repeat("\x5a\x01\xff\x80", 40), 0, $length);
                $this->assertSame(bin2hex(sodium_crypto_generichash($message, '', 32)), bin2hex(Nano::blake2b($message, 32)));
            }
        }
    }

    public function testAddressChecksum(): void
    {
        $this->assertTrue(Nano::validAddress(self::ADDRESS));
        $this->assertTrue(Nano::validAddress('nano_1111111111111111111111111111111111111111111111111111hifc8npp'));
        $this->assertTrue(Nano::validAddress('xrb_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3'));
        // one character of the checksum changed
        $this->assertFalse(Nano::validAddress('nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr4'));
        $this->assertFalse(Nano::validAddress('nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuoh'));
        $this->assertFalse(Nano::validAddress('bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq'));
    }

    public function testAmountIsUniquePerInvoiceAndExactInRaw(): void
    {
        // 12.34 XNO -> 12.340 XNO + invoice 1007 % 1000 = 7 millionths
        $micro = Nano::microAmount('12.34', 1007);
        $this->assertSame(12340007, $micro);
        $this->assertSame('12.340007', Nano::xno($micro));
        $this->assertSame('12340007000000000000000000000000', Nano::raw($micro));
        $this->assertSame(32, strlen(Nano::raw($micro)));

        // rounded up to 0.001 XNO, never down to zero
        $this->assertSame(1001 * 1000 + 5, Nano::microAmount('1.0001', 5));
        $this->assertSame(1000 + 999, Nano::microAmount('0.00', 1999));
        $this->assertSame(1001, Nano::microAmount('0,001', 1));

        // a large price stays exact: the raw amount is a string, not an int or float
        $this->assertSame('5000000999' . str_repeat('0', 24), Nano::raw(Nano::microAmount('5000', 999)));
        $this->assertNotSame(Nano::microAmount('10', 1), Nano::microAmount('10', 2));
    }

    public function testPendingAmountIsReadBackFromTheInvoice(): void
    {
        $this->assertSame(12340007, Nano::pendingMicro('nano-expect:12340007'));
        $this->assertNull(Nano::pendingMicro(''));
        $this->assertNull(Nano::pendingMicro(self::SEND_A));
        $this->assertNull(Nano::pendingMicro('nano-expect:12x'));
    }

    public function testExactAmountMatchesAndOneRawOffDoesNot(): void
    {
        $raw = Nano::raw(12340007);
        $nano = $this->nano([self::receive(self::SEND_A, $raw, 2000)]);

        $this->assertSame(self::SEND_A, $nano->findPayment(['address' => self::ADDRESS], $raw, 1000));

        $off = $this->nano([self::receive(self::SEND_A, '12340007000000000000000000000001', 2000)]);
        $this->assertNull($off->findPayment(['address' => self::ADDRESS], $raw, 1000));
    }

    public function testReceivableAndEmptyAnswers(): void
    {
        $raw = Nano::raw(2000003);

        // not yet received by the wallet: keyed by the send block hash
        $nano = $this->nano([], [self::SEND_B => ['amount' => $raw, 'source' => self::ADDRESS]]);
        $this->assertSame(self::SEND_B, $nano->findPayment(['address' => self::ADDRESS], $raw, 1000));

        // the node answers "blocks": "" when nothing is receivable
        $empty = $this->nano([], '');
        $this->assertSame([], $empty->entries(['address' => self::ADDRESS]));
        $this->assertNull($empty->findPayment(['address' => self::ADDRESS], $raw, 1000));
    }

    public function testReceivableThenReceivedIsOneSendHash(): void
    {
        $raw = Nano::raw(2000003);
        $before = $this->nano([], [self::SEND_B => ['amount' => $raw, 'source' => self::ADDRESS]]);
        $after = $this->nano([self::receive(self::SEND_B, $raw, 5000)], '');

        $this->assertSame(
            $before->findPayment(['address' => self::ADDRESS], $raw, 1000),
            $after->findPayment(['address' => self::ADDRESS], $raw, 1000)
        );
    }

    public function testUsedHashOldBlockAndUnconfirmedAreRefused(): void
    {
        $raw = Nano::raw(2000003);

        $used = $this->nano([self::receive(self::SEND_A, $raw, 5000)], '', [self::SEND_A]);
        $this->assertNull($used->findPayment(['address' => self::ADDRESS], $raw, 1000));

        $old = $this->nano([self::receive(self::SEND_A, $raw, 500)]);
        $this->assertNull($old->findPayment(['address' => self::ADDRESS], $raw, 1000));

        $unconfirmed = $this->nano([self::receive(self::SEND_A, $raw, 5000, 'false')]);
        $this->assertNull($unconfirmed->findPayment(['address' => self::ADDRESS], $raw, 1000));

        // a received block the node has no time for (0) is older than its records, never a new payment
        // (node.somenano.com answered local_timestamp "0" for pre-2019 receives, recorded 2026-12-24);
        // a receivable transfer of the same amount still counts
        $noTime = $this->nano([self::receive(self::SEND_A, $raw, 0)]);
        $this->assertNull($noTime->findPayment(['address' => self::ADDRESS], $raw, 1000));

        $pending = $this->nano([self::receive(self::SEND_A, $raw, 0)], [self::SEND_B => ['amount' => $raw, 'source' => self::ADDRESS]]);
        $this->assertSame(self::SEND_B, $pending->findPayment(['address' => self::ADDRESS], $raw, 1000));
    }

    public function testHandlerFindsTheWaitingInvoiceAndPassesTheHash(): void
    {
        $now = time();
        $raw = Nano::raw(3000042);
        $nano = $this->nano(
            [self::receive(self::SEND_A, $raw, $now)],
            '',
            [],
            [
                ['invoice_id' => 41, 'invoice_date_creat' => $now - 60, 'invoice_payer_requisites' => 'nano-expect:3000041'],
                ['invoice_id' => 42, 'invoice_date_creat' => $now - 60, 'invoice_payer_requisites' => 'nano-expect:3000042'],
                ['invoice_id' => 43, 'invoice_date_creat' => $now - 90000, 'invoice_payer_requisites' => 'nano-expect:3000042'],
            ]
        );

        $this->assertSame(42, $nano->check_id([]));
        $this->assertSame(self::SEND_A, $nano->check_payer_requisites([]));
        $this->assertTrue($nano->check_out([], [], ['invoice_id' => 42]));
        $this->assertNotTrue($nano->check_out([], [], ['invoice_id' => 41]));
    }

    public function testHandlerWithoutPaymentReturnsZero(): void
    {
        $nano = $this->nano([], '', [], [
            ['invoice_id' => 7, 'invoice_date_creat' => time(), 'invoice_payer_requisites' => 'nano-expect:1000007'],
        ]);

        $this->assertSame(0, $nano->check_id([]));
        $this->assertSame('', $nano->check_payer_requisites([]));
        $this->assertNotTrue($nano->check_out([], [], ['invoice_id' => 7]));
    }

    public function testFormShowsAmountUriAndRemembersIt(): void
    {
        $nano = $this->nano();
        $html = $nano->Form(1007, ['address' => self::ADDRESS], ['invoice_pay' => '12.34', 'invoice_date_creat' => time()], 'XNO', '');

        $this->assertStringContainsString('12.340007 XNO', $html);
        $this->assertStringContainsString('nano:' . self::ADDRESS . '?amount=12340007000000000000000000000000', $html);
        $this->assertStringContainsString('https://nanexplorer.com/nano/accounts/' . self::ADDRESS, $html);
        $this->assertSame([1007 => 12340007], $nano->remembered);

        // shown again: the remembered amount wins over a changed price
        $again = $this->nano();
        $html = $again->Form(1007, ['address' => self::ADDRESS], ['invoice_pay' => '99', 'invoice_payer_requisites' => 'nano-expect:12340007'], 'XNO', '');
        $this->assertStringContainsString('12.340007 XNO', $html);
        $this->assertSame([], $again->remembered);

        $this->assertStringContainsString('не настроена', $nano->Form(1, ['address' => 'nano_bad'], [], 'XNO', ''));
    }
}
