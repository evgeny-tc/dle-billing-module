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

    /**
     * Nano with the database replaced by arrays and the node by a callback.
     *
     * $history and $receivable are one page each, or a list of pages when $paged is true.
     * $sent: send-block hash => [local_timestamp, destination]; a hash not listed was sent "now"
     * to ADDRESS.
     */
    private function nano(
        array $history = [],
        mixed $receivable = '',
        array $used = [],
        array $waiting = [],
        array $sent = [],
        bool $paged = false,
        array $taken = []
    ): Nano {
        $nano = new class extends Nano {
            public array $used = [];
            public array $waitingRows = [];
            public array $remembered = [];
            public array $taken = [];
            public array $requests = [];

            protected function hashUsed(string $hash, int $exceptId = 0): bool
            {
                return isset($this->used[$hash]) && $this->used[$hash] !== $exceptId;
            }

            protected function waitingInvoices(int $since, int $afterId = 0): array
            {
                $rows = array_values(array_filter(
                    $this->waitingRows,
                    fn ($r) => $r['invoice_date_creat'] >= $since && $r['invoice_id'] > $afterId
                ));
                usort($rows, fn ($a, $b) => $a['invoice_id'] <=> $b['invoice_id']);

                return array_slice($rows, 0, 200);
            }

            protected function takenAmounts(int $exceptId): array
            {
                return array_filter($this->taken, fn ($id) => $id !== $exceptId);
            }

            protected function rememberAmount(int $id, int $micro): void
            {
                $this->remembered[$id] = $micro;
                $this->taken[$micro] ??= $id;
            }

            protected static function paymentConfig(): array
            {
                return ['address' => 'nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3', 'hours' => 24];
            }
        };

        // a used hash belongs to invoice 0 (some other invoice) unless given as hash => invoice id
        foreach ($used as $key => $value) {
            is_int($key) ? $nano->used[$value] = -1 : $nano->used[$key] = $value;
        }

        $nano->waitingRows = $waiting;
        $nano->taken = $taken;
        $historyPages = $paged ? $history : [$history];
        $receivablePages = $paged ? $receivable : [$receivable];

        $nano->rpc = static function (array $request) use ($nano, $historyPages, $receivablePages, $sent): array {
            $nano->requests[] = $request;

            if ($request['action'] === 'account_history') {
                $page = isset($request['head']) ? (int) hexdec(substr($request['head'], 0, 4)) : 0;
                $answer = ['account' => self::ADDRESS, 'history' => $historyPages[$page] ?? []];

                if (isset($historyPages[$page + 1])) {
                    $answer['previous'] = sprintf('%04X', $page + 1) . str_repeat('E', 60);
                }

                return $answer;
            }

            if ($request['action'] === 'receivable') {
                return ['blocks' => $receivablePages[intdiv((int) ($request['offset'] ?? 0), 100)] ?? ''];
            }

            $blocks = [];

            foreach ($request['hashes'] as $hash) {
                [$time, $to] = $sent[$hash] ?? [time(), self::ADDRESS];
                $blocks[$hash] = [
                    'subtype' => 'send',
                    'local_timestamp' => (string) $time,
                    'confirmed' => 'true',
                    'contents' => ['type' => 'state', 'link_as_account' => $to],
                ];
            }

            return ['blocks' => $blocks];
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

    /** Review #1: the 64-character send hash fits the requisites column, new installs and upgrades. */
    public function testRequisitesColumnHoldsTheSendHash(): void
    {
        $install = file_get_contents(ROOT_DIR . '/install.xml');
        $this->assertStringContainsString('`invoice_payer_requisites` varchar(64) NOT NULL', $install);

        $upgrade = file_get_contents(MODULE_PATH . '/upgrades/1.0.5.php');
        $this->assertStringContainsString('MODIFY `invoice_payer_requisites` varchar(64) NOT NULL', $upgrade);
        $this->assertSame(64, strlen(self::SEND_A));
    }

    /** Review #2: invoices 7 and 1007 at the same price get different amounts, kept once chosen. */
    public function testAmountIsUniqueAmongWaitingInvoices(): void
    {
        $this->assertSame(Nano::microAmount('10', 7), Nano::microAmount('10', 1007));

        $nano = $this->nano();
        $nano->Form(7, ['address' => self::ADDRESS], ['invoice_pay' => '10', 'invoice_date_creat' => time()], 'XNO', '');
        $nano->Form(1007, ['address' => self::ADDRESS], ['invoice_pay' => '10', 'invoice_date_creat' => time()], 'XNO', '');
        $nano->Form(2007, ['address' => self::ADDRESS], ['invoice_pay' => '10', 'invoice_date_creat' => time()], 'XNO', '');

        $this->assertSame([7 => 10000007, 1007 => 10000008, 2007 => 10000009], $nano->remembered);

        // every millionth of the thousandth taken: the next thousandth
        $full = [];

        for ($tag = 0; $tag < 1000; $tag++) {
            $full[10000000 + $tag] = $tag + 1;
        }

        $this->assertSame(10001000, Nano::freeAmount(10000005, $full));
        $this->assertSame(10000005, Nano::freeAmount(10000005, []));
    }

    /** Review #3: a receivable transfer sent before the invoice was created does not pay it. */
    public function testOldReceivableDoesNotPayANewInvoice(): void
    {
        $raw = Nano::raw(2000003);
        $receivable = [self::SEND_B => ['amount' => $raw, 'source' => self::ADDRESS]];

        $old = $this->nano([], $receivable, [], [], [self::SEND_B => [500, self::ADDRESS]]);
        $this->assertNull($old->findPayment(['address' => self::ADDRESS], $raw, 1000));

        $noTime = $this->nano([], $receivable, [], [], [self::SEND_B => [0, self::ADDRESS]]);
        $this->assertNull($noTime->findPayment(['address' => self::ADDRESS], $raw, 1000));

        $new = $this->nano([], $receivable, [], [], [self::SEND_B => [1500, self::ADDRESS]]);
        $this->assertSame(self::SEND_B, $new->findPayment(['address' => self::ADDRESS], $raw, 1000));

        // received after the invoice was created, but sent before it: not this invoice's payment
        $pocketed = $this->nano([self::receive(self::SEND_A, $raw, 2000)], '', [], [], [self::SEND_A => [900, self::ADDRESS]]);
        $this->assertNull($pocketed->findPayment(['address' => self::ADDRESS], $raw, 1000));
    }

    /** Review #4: the payment is found on a later page of the account history. */
    public function testHistoryIsReadPageByPage(): void
    {
        $raw = Nano::raw(4000004);
        $filler = [];

        for ($i = 0; $i < 100; $i++) {
            $filler[] = self::receive(sprintf('%064X', $i + 1), Nano::raw(1000001), 5000);
        }

        $nano = $this->nano([$filler, $filler, [self::receive(self::SEND_A, $raw, 4000)]], [''], [], [], [], true);
        $this->assertSame(self::SEND_A, $nano->findPayment(['address' => self::ADDRESS], $raw, 1000));

        $heads = array_column(array_filter($nano->requests, fn ($r) => $r['action'] === 'account_history'), 'head');
        $this->assertCount(2, $heads);

        // blocks older than the invoice end the reading: the next page is not requested
        $old = $filler;
        $old[99] = self::receive(sprintf('%064X', 500), Nano::raw(1000001), 500);
        $stop = $this->nano([$old, [self::receive(self::SEND_A, $raw, 4000)]], [''], [], [], [], true);
        $this->assertNull($stop->findPayment(['address' => self::ADDRESS], $raw, 1000));
        $this->assertCount(1, array_filter($stop->requests, fn ($r) => $r['action'] === 'account_history'));
    }

    /** Review #5: receivable transfers past the first 100 are read too. */
    public function testReceivableIsReadPageByPage(): void
    {
        $raw = Nano::raw(5000005);
        $page = [];

        for ($i = 0; $i < 100; $i++) {
            $page[sprintf('%064X', $i + 1)] = ['amount' => Nano::raw(1000001), 'source' => self::ADDRESS];
        }

        $nano = $this->nano([], [$page, [self::SEND_B => ['amount' => $raw, 'source' => self::ADDRESS]]], [], [], [], true);
        $this->assertSame(self::SEND_B, $nano->findPayment(['address' => self::ADDRESS], $raw, 1000));

        $offsets = array_column(array_filter($nano->requests, fn ($r) => $r['action'] === 'receivable'), 'offset');
        $this->assertSame(['0', '100'], $offsets);
    }

    /** Review #6: cron reaches invoices past the first 200 waiting ones. */
    public function testCronWalksPastTheFirstPageOfInvoices(): void
    {
        $now = time();
        $raw = Nano::raw(9000230);
        $waiting = [];

        for ($id = 1; $id <= 250; $id++) {
            $waiting[] = ['invoice_id' => $id, 'invoice_date_creat' => $now - 60, 'invoice_payer_requisites' => 'nano-expect:' . (9000000 + $id)];
        }

        $nano = $this->nano([self::receive(self::SEND_A, $raw, $now)], '', [], $waiting);

        $this->assertSame(230, $nano->check_id([]));
        $this->assertSame(self::SEND_A, $nano->check_payer_requisites([]));
        $this->assertCount(1, array_filter($nano->requests, fn ($r) => $r['action'] === 'account_history'));
    }

    /** Review #7: an invoice reopened with the send hash in its requisites is paid again by cron. */
    public function testReopenedInvoiceWithTheHashIsRetried(): void
    {
        $now = time();
        $row = ['invoice_id' => 55, 'invoice_date_creat' => $now - 60, 'invoice_payer_requisites' => self::SEND_A];

        // the hash is written in this invoice only
        $nano = $this->nano([], '', [self::SEND_A => 55], [$row]);
        $this->assertSame(55, $nano->check_id([]));
        $this->assertSame(self::SEND_A, $nano->check_payer_requisites([]));
        $this->assertTrue($nano->check_out([], [], ['invoice_id' => 55]));

        // the same hash already paid another invoice
        $twice = $this->nano([], '', [self::SEND_A => 54], [$row]);
        $this->assertSame(0, $twice->check_id([]));

        // a send to another account, or sent before the invoice, is not accepted
        $other = $this->nano([], '', [self::SEND_A => 55], [$row], [self::SEND_A => [$now, 'nano_1111111111111111111111111111111111111111111111111111hifc8npp']]);
        $this->assertSame(0, $other->check_id([]));

        $early = $this->nano([], '', [self::SEND_A => 55], [$row], [self::SEND_A => [$now - 3600, self::ADDRESS]]);
        $this->assertSame(0, $early->check_id([]));

        // the payment page does not replace the hash with a new amount
        $html = $early->Form(55, ['address' => self::ADDRESS], ['invoice_pay' => '1', 'invoice_payer_requisites' => self::SEND_A, 'invoice_date_creat' => $now - 60], 'XNO', '');
        $this->assertStringContainsString('уже найден', $html);
        $this->assertSame([], $early->remembered);
    }
}
