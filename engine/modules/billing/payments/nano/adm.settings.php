<?php
/**
 * DLE Billing — Nano (XNO)
 *
 * Оплата в Nano (XNO) прямо на кошелёк владельца сайта, без платёжного посредника и без ключей:
 * модуль знает только адрес и сам находит платёж в сети через публичный узел.
 *
 * У перевода Nano нет комментария, поэтому каждая квитанция получает свою точную сумму: цена,
 * округлённая вверх до 0.001 XNO, плюс (номер квитанции % 1000) миллионных XNO, а если такая сумма
 * уже есть у другой неоплаченной квитанции — следующая свободная. Сумма запоминается в квитанции при
 * первом показе и больше не меняется. Платёж засчитывается, когда на адрес пришёл перевод ровно на
 * эту сумму, отправленный после создания квитанции; хеш send-блока (64 символа) записывается в
 * квитанцию, и один перевод не может оплатить две квитанции.
 *
 * Проверка: кнопка «Проверить оплату» на странице квитанции и, по желанию, cron на адрес
 * обработчика платежей (…&payment=nano), который за один вызов засчитывает одну найденную оплату.
 *
 * @link          https://github.com/evgeny-tc/dle-billing-module
 * @link          https://docs.nano.org/commands/rpc-protocol/
 */

namespace Billing;

if (!class_exists(__NAMESPACE__ . '\Nano', false)) {
    Class Nano implements IPayment
    {
        public string $doc = 'https://docs.nano.org/commands/rpc-protocol/';

        public $DevTools = null;

        /** Публичный узел без ключа, если в настройках узел не указан. */
        public const DEFAULT_NODE = 'https://rainstorm.city/api';

        public const EXPLORER = 'https://nanexplorer.com/nano/';

        /** 1 миллионная XNO = 10^24 raw. */
        private const MICRO_ZEROS = '000000000000000000000000';

        private const ALPHABET = '13456789abcdefghijkmnopqrstuwxyz';

        private const PENDING = 'nano-expect:';

        /** Сколько блоков истории и неполученных переводов читать за один запрос. */
        private const SCAN = 100;

        /** Не больше стольких страниц истории и неполученных переводов за одну проверку. */
        private const MAX_PAGES = 50;

        /** Сколько ждущих квитанций читать из базы за один запрос. */
        private const INVOICE_PAGE = 200;

        /** Допуск на расхождение часов сайта и узла, секунд. */
        private const SLACK = 60;

        private const HASH = '/^[0-9A-F]{64}$/';

        /** Найденная оплата для обработчика: [invoice_id, send_hash]. */
        private ?array $found = null;

        /** @var array<string, array{time: int, destination: string, confirmed: bool}|null> */
        private array $sendBlocks = [];

        /** Для тестов: function(array $request): ?array вместо HTTP-запроса к узлу. */
        public $rpc = null;

        public function Settings(array $config): array
        {
            $address = htmlspecialchars((string) ($config['address'] ?? ''), ENT_QUOTES, 'UTF-8');
            $node = htmlspecialchars((string) ($config['node'] ?? ''), ENT_QUOTES, 'UTF-8');
            $hours = htmlspecialchars((string) ($config['hours'] ?? '24'), ENT_QUOTES, 'UTF-8');

            $check = '';

            if ($address !== '' && !self::validAddress((string) $config['address'])) {
                $check = '<div style="color:#c62828">Адрес не похож на адрес Nano: проверьте его.</div>';
            }

            return [
                [
                    'Адрес кошелька Nano:',
                    'Адрес вида <b>nano_…</b>, на который покупатели переводят XNO. Seed и ключи модулю не нужны. '
                    . 'Курс задаётся в поле «Конвертация»: сколько XNO стоит 1 единица валюты сайта; валюта платёжной системы — XNO.',
                    '<input name="save_con[address]" class="form-control" type="text" value="' . $address . '" style="width: 100%">' . $check,
                ],
                [
                    'Узел Nano (RPC):',
                    'Пусто — публичный узел без ключа ' . self::DEFAULT_NODE . '. Можно указать свой узел (nano_node).',
                    '<input name="save_con[node]" class="form-control" type="text" value="' . $node . '" placeholder="' . self::DEFAULT_NODE . '" style="width: 100%">',
                ],
                [
                    'Срок ожидания оплаты, часов:',
                    'Сколько часов после создания квитанции cron ищет её оплату.',
                    '<input name="save_con[hours]" class="form-control" type="number" min="1" value="' . $hours . '" style="width: 100%">',
                ],
            ];
        }

        public function Form(int $id, array $config_payment, array $invoice, string $currency, string $desc): string
        {
            $address = trim((string) ($config_payment['address'] ?? ''));

            if (!self::validAddress($address)) {
                return '<div class="billing-alert">Оплата в Nano не настроена: в настройках нет адреса кошелька.</div>';
            }

            $requisites = (string) ($invoice['invoice_payer_requisites'] ?? '');
            $created = (int) ($invoice['invoice_date_creat'] ?? 0);
            $unpaid = empty($invoice['invoice_date_pay']);

            // Квитанцию уже захватил найденный перевод, но зачисление сорвалось и квитанция снова
            // открыта с хешем перевода в реквизитах: зачисляем тот же перевод ещё раз.
            if ($unpaid && self::isHash($requisites)) {
                if ($this->DevTools && $this->verifiedHash($config_payment, $requisites, $created, $id)) {
                    $done = $this->register($invoice, $id, $requisites);

                    if ($done !== null) {
                        return $done;
                    }
                }

                return '<div class="billing-nano">
                    <p>Перевод для квитанции #' . $id . ' уже найден, зачисление не завершилось.</p>
                    <p><a href="' . self::EXPLORER . 'blocks/' . $requisites . '" target="_blank" rel="noopener">Перевод в сети</a></p>
                    ' . $this->checkButton() . '
                </div>';
            }

            $micro = self::pendingMicro($requisites);

            if ($micro === null) {
                $micro = $this->allocateAmount((string) ($invoice['invoice_pay'] ?? '0'), $id);
            }

            if ($this->DevTools && $unpaid) {
                $hash = $this->findPayment($config_payment, self::raw($micro), $created, $id);

                if ($hash !== null) {
                    $done = $this->register($invoice, $id, $hash);

                    if ($done !== null) {
                        return $done;
                    }
                }
            }

            $xno = self::xno($micro);
            $uri = 'nano:' . $address . '?amount=' . self::raw($micro);

            return '<div class="billing-nano">
                <p>Переведите <b>ровно ' . $xno . ' XNO</b> на адрес:</p>
                <p><code style="word-break: break-all">' . $address . '</code></p>
                <p>Сумма уникальна для квитанции #' . $id . ': по ней платёж и находится, комментарий не нужен.</p>
                <p><a href="' . $uri . '" class="btn">Открыть в кошельке</a>
                   <a href="' . self::EXPLORER . 'accounts/' . $address . '" target="_blank" rel="noopener">Адрес в обозревателе</a></p>
                ' . $this->checkButton() . '
            </div>';
        }

        /**
         * Обработчик (cron): находит одну оплаченную квитанцию Nano и отдаёт её номер.
         *
         * Просматривает все ждущие квитанции страницами по INVOICE_PAGE (по номеру), а не только
         * первые; за один вызов засчитывается не больше одной оплаты.
         */
        public function check_id(array $data): int
        {
            $this->found = null;

            $config = static::paymentConfig();
            $hours = max(1, (int) ($config['hours'] ?? 24));
            $since = time() - $hours * 3600;
            $entries = null;
            $after = 0;

            do {
                $rows = $this->waitingInvoices($since, $after);

                foreach ($rows as $row) {
                    $id = (int) $row['invoice_id'];
                    $requisites = (string) $row['invoice_payer_requisites'];
                    $created = (int) $row['invoice_date_creat'];
                    $after = max($after, $id);

                    // захвачена переводом, но зачисление сорвалось: тот же перевод, если он настоящий
                    if (self::isHash($requisites)) {
                        if ($this->verifiedHash($config, $requisites, $created, $id)) {
                            $this->found = [$id, $requisites];

                            return $id;
                        }

                        continue;
                    }

                    $micro = self::pendingMicro($requisites);

                    if ($micro === null) {
                        continue;
                    }

                    $entries ??= $this->entries($config, $since);
                    $hash = $this->match($config, $entries, self::raw($micro), $created, $id);

                    if ($hash !== null) {
                        $this->found = [$id, $hash];

                        return $id;
                    }
                }
            } while (count($rows) >= self::INVOICE_PAGE);

            return 0;
        }

        public function check_payer_requisites(array $data): string
        {
            return $this->found ? $this->found[1] : '';
        }

        public function check_ok(array $result): string
        {
            return 'OK';
        }

        public function check_out(array $result, array $config_payment, array $invoice): string|bool
        {
            if (!$this->found || (int) $invoice['invoice_id'] !== $this->found[0]) {
                return 'Nano: payment not found';
            }

            return true;
        }

        /**
         * Хеш send-блока перевода ровно на $raw, отправленного не раньше $since и ещё не
         * оплатившего другую квитанцию, или null.
         */
        public function findPayment(array $config, string $raw, int $since, int $invoiceId = 0): ?string
        {
            return $this->match($config, $this->entries($config, $since), $raw, $since, $invoiceId);
        }

        /**
         * Переводы на адрес: полученные (история, raw-режим: link = хеш send-блока) и ещё не
         * полученные кошельком (receivable, ключ = хеш send-блока). Обе выборки читаются
         * постранично: история — от новых блоков к старым, пока блоки не станут старше $since,
         * неполученные — со смещением, пока страница полная. Не больше MAX_PAGES страниц каждой.
         *
         * @return array<int, array{hash: string, amount: string, time: int}>
         */
        public function entries(array $config, int $since = 0): array
        {
            $address = trim((string) ($config['address'] ?? ''));

            if (!self::validAddress($address)) {
                return [];
            }

            $out = [];
            $head = null;

            for ($page = 0; $page < self::MAX_PAGES; $page++) {
                $request = [
                    'action' => 'account_history',
                    'account' => $address,
                    'count' => (string) self::SCAN,
                    'raw' => 'true',
                ];

                if ($head !== null) {
                    $request['head'] = $head;
                }

                $history = $this->call($config, $request);
                $blocks = is_array($history['history'] ?? null) ? $history['history'] : [];
                $older = false;

                foreach ($blocks as $block) {
                    if (!is_array($block)) {
                        continue;
                    }

                    // local_timestamp 0: the node has no time for the block because it is older than its
                    // own records, so it and everything after it in the history is older than any invoice.
                    $time = (int) ($block['local_timestamp'] ?? 0);

                    if ($time <= 0 || ($since > 0 && $time < $since - self::SLACK)) {
                        $older = true;

                        break;
                    }

                    if (($block['subtype'] ?? $block['type'] ?? '') !== 'receive' || ($block['confirmed'] ?? 'true') !== 'true') {
                        continue;
                    }

                    $out[] = [
                        'hash' => strtoupper((string) ($block['link'] ?? '')),
                        'amount' => (string) ($block['amount'] ?? ''),
                        'time' => $time,
                    ];
                }

                $head = strtoupper((string) ($history['previous'] ?? ''));

                if ($older || !$blocks || !preg_match(self::HASH, $head)) {
                    break;
                }
            }

            for ($page = 0; $page < self::MAX_PAGES; $page++) {
                $receivable = $this->call($config, [
                    'action' => 'receivable',
                    'account' => $address,
                    'count' => (string) self::SCAN,
                    'offset' => (string) ($page * self::SCAN),
                    'source' => 'true',
                    'include_only_confirmed' => 'true',
                ]);

                // Без переводов узел отвечает "blocks": "" (строкой).
                $blocks = $receivable['blocks'] ?? [];

                if (!is_array($blocks) || !$blocks) {
                    break;
                }

                foreach ($blocks as $hash => $info) {
                    $out[] = [
                        'hash' => strtoupper((string) $hash),
                        'amount' => (string) (is_array($info) ? ($info['amount'] ?? '') : $info),
                        'time' => 0,
                    ];
                }

                if (count($blocks) < self::SCAN) {
                    break;
                }
            }

            return $out;
        }

        /**
         * Первый перевод ровно на $raw, который отправлен не раньше создания квитанции (по времени
         * send-блока на узле; перевод без известного времени не засчитывается) и хеш которого не
         * записан в другой квитанции.
         */
        public function match(array $config, array $entries, string $raw, int $since, int $invoiceId = 0): ?string
        {
            foreach ($entries as $entry) {
                if (ltrim($entry['amount'], '0') !== $raw || !preg_match(self::HASH, $entry['hash'])) {
                    continue;
                }

                if ($entry['time'] > 0 && $since > 0 && $entry['time'] < $since - self::SLACK) {
                    continue;
                }

                if ($this->hashUsed($entry['hash'], $invoiceId)) {
                    continue;
                }

                $sent = (int) ($this->sendBlock($config, $entry['hash'])['time'] ?? 0);

                if ($sent <= 0 || ($since > 0 && $sent < $since - self::SLACK)) {
                    continue;
                }

                return $entry['hash'];
            }

            return null;
        }

        /**
         * Хеш из реквизитов квитанции — подтверждённый send-блок на адрес сайта, отправленный не
         * раньше создания квитанции и не записанный в другой квитанции.
         */
        public function verifiedHash(array $config, string $hash, int $since, int $invoiceId): bool
        {
            $address = self::normalAddress(trim((string) ($config['address'] ?? '')));
            $block = $this->sendBlock($config, $hash);

            return $block !== null
                && $block['confirmed']
                && $block['destination'] === $address
                && $block['time'] > 0
                && ($since <= 0 || $block['time'] >= $since - self::SLACK)
                && !$this->hashUsed($hash, $invoiceId);
        }

        /**
         * Send-блок по хешу (blocks_info): время на узле, получатель, подтверждён ли.
         *
         * @return array{time: int, destination: string, confirmed: bool}|null
         */
        public function sendBlock(array $config, string $hash): ?array
        {
            $hash = strtoupper($hash);

            if (!preg_match(self::HASH, $hash)) {
                return null;
            }

            if (!array_key_exists($hash, $this->sendBlocks)) {
                $answer = $this->call($config, ['action' => 'blocks_info', 'hashes' => [$hash], 'json_block' => 'true']);
                $info = $answer['blocks'][$hash] ?? null;
                $block = null;

                if (is_array($info)) {
                    $contents = is_array($info['contents'] ?? null) ? $info['contents'] : [];
                    $send = ($info['subtype'] ?? $contents['type'] ?? '') === 'send';

                    if ($send) {
                        $block = [
                            'time' => (int) ($info['local_timestamp'] ?? 0),
                            'destination' => self::normalAddress((string) ($contents['link_as_account'] ?? $contents['destination'] ?? '')),
                            'confirmed' => ($info['confirmed'] ?? '') === 'true',
                        ];
                    }
                }

                $this->sendBlocks[$hash] = $block;
            }

            return $this->sendBlocks[$hash];
        }

        /**
         * Сумма для квитанции, которой нет ни у одной другой неоплаченной квитанции Nano.
         * Записывается в квитанцию; при одновременном выборе одной суммы её сохраняет квитанция
         * с меньшим номером, другая берёт следующую свободную.
         */
        protected function allocateAmount(string $price, int $id): int
        {
            $base = self::microAmount($price, $id);
            $micro = $base;

            for ($try = 0; $try < 3; $try++) {
                $micro = self::freeAmount($base, $this->takenAmounts($id));
                $this->rememberAmount($id, $micro);

                $holder = $this->takenAmounts($id)[$micro] ?? null;

                if ($holder === null || $holder > $id) {
                    break;
                }
            }

            return $micro;
        }

        /**
         * Первая свободная сумма начиная с $base: следующие миллионные в той же тысячной, затем
         * следующие тысячные XNO.
         *
         * @param array<int, int> $taken сумма в миллионных => номер квитанции
         */
        public static function freeAmount(int $base, array $taken): int
        {
            for ($step = 0; $step < 100000; $step++) {
                if (!isset($taken[$base + $step])) {
                    return $base + $step;
                }
            }

            return $base;
        }

        public static function isHash(string $value): bool
        {
            return (bool) preg_match(self::HASH, $value);
        }

        private static function normalAddress(string $address): string
        {
            return str_starts_with($address, 'xrb_') ? 'nano_' . substr($address, 4) : $address;
        }

        /** Зачисляет квитанцию переводом $hash; null — не зачислена (показать форму). */
        private function register(array $invoice, int $id, string $hash): ?string
        {
            $invoice['invoice_id'] = $invoice['invoice_id'] ?? $id;
            $invoice['invoice_paysys'] = 'nano';

            try {
                if ($this->DevTools->invoiceRegisterPay($invoice, $hash)) {
                    return '<div class="billing-alert">Оплата получена, квитанция #' . $id . ' оплачена. '
                        . '<a href="' . self::EXPLORER . 'blocks/' . $hash . '" target="_blank" rel="noopener">Перевод в сети</a></div>';
                }
            } catch (\Throwable $e) {
                return '<div class="billing-alert">' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</div>';
            }

            return null;
        }

        private function checkButton(): string
        {
            $formHash = $this->DevTools ? htmlspecialchars((string) $this->DevTools->hash, ENT_QUOTES, 'UTF-8') : '';

            return '<form action="" method="post">
                    <input type="hidden" name="billingHash" value="' . $formHash . '">
                    <input type="hidden" name="billingPayment" value="nano">
                    <input type="submit" name="submit" class="btn" value="Проверить оплату">
                </form>';
        }

        /**
         * Сумма в миллионных XNO: цена вверх до 0.001 XNO плюс номер квитанции % 1000.
         * Целое число: raw (10^30 за XNO) не помещается в int PHP, поэтому raw — строка.
         */
        public static function microAmount(string $price, int $invoiceId): int
        {
            $milli = (int) ceil(round((float) str_replace(',', '.', $price) * 1000, 6));

            return max(1, $milli) * 1000 + ($invoiceId % 1000);
        }

        public static function raw(int $micro): string
        {
            return $micro . self::MICRO_ZEROS;
        }

        public static function xno(int $micro): string
        {
            return intdiv($micro, 1000000) . '.' . str_pad((string) ($micro % 1000000), 6, '0', STR_PAD_LEFT);
        }

        public static function pendingMicro(string $requisites): ?int
        {
            return preg_match('/^' . self::PENDING . '(\d{1,15})$/', $requisites, $m) ? (int) $m[1] : null;
        }

        /**
         * Адрес nano_ (или xrb_) с верной контрольной суммой: blake2b-40 открытого ключа в
         * обратном порядке байтов.
         */
        public static function validAddress(string $address): bool
        {
            if (!preg_match('/^(?:nano|xrb)_([13][13-9a-km-uw-z]{59})$/', $address, $m)) {
                return false;
            }

            $bits = '';

            foreach (str_split($m[1]) as $char) {
                $bits .= str_pad(decbin(strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
            }

            $bytes = static function (string $bits): string {
                $out = '';

                foreach (str_split($bits, 8) as $byte) {
                    $out .= chr(bindec($byte));
                }

                return $out;
            };

            $key = $bytes(substr($bits, 4, 256));
            $checksum = $bytes(substr($bits, 260, 40));

            return hash_equals(strrev(self::blake2b($key, 5)), $checksum);
        }

        /**
         * BLAKE2b (RFC 7693) для сообщения до 128 байт, с длиной результата $outlen (1..64).
         * sodium даёт не меньше 16 байт, а контрольной сумме Nano нужно 5. 64-битные слова
         * хранятся как пары 32-битных половин [hi, lo], чтобы не переполнять int PHP.
         */
        public static function blake2b(string $message, int $outlen): string
        {
            static $iv = [
                [0x6a09e667, 0xf3bcc908], [0xbb67ae85, 0x84caa73b], [0x3c6ef372, 0xfe94f82b], [0xa54ff53a, 0x5f1d36f1],
                [0x510e527f, 0xade682d1], [0x9b05688c, 0x2b3e6c1f], [0x1f83d9ab, 0xfb41bd6b], [0x5be0cd19, 0x137e2179],
            ];
            static $sigma = [
                [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15],
                [14, 10, 4, 8, 9, 15, 13, 6, 1, 12, 0, 2, 11, 7, 5, 3],
                [11, 8, 12, 0, 5, 2, 15, 13, 10, 14, 3, 6, 7, 1, 9, 4],
                [7, 9, 3, 1, 13, 12, 11, 14, 2, 6, 5, 10, 4, 0, 15, 8],
                [9, 0, 5, 7, 2, 4, 10, 15, 14, 1, 11, 12, 6, 8, 3, 13],
                [2, 12, 6, 10, 0, 11, 8, 3, 4, 13, 7, 5, 15, 14, 1, 9],
                [12, 5, 1, 15, 14, 13, 4, 10, 0, 7, 6, 3, 9, 2, 8, 11],
                [13, 11, 7, 14, 12, 1, 3, 9, 5, 0, 15, 4, 8, 6, 2, 10],
                [6, 15, 14, 9, 11, 3, 0, 8, 12, 2, 13, 7, 1, 4, 10, 5],
                [10, 2, 8, 4, 7, 6, 1, 5, 15, 11, 9, 14, 3, 12, 13, 0],
            ];

            $length = strlen($message);

            if ($length > 128 || $outlen < 1 || $outlen > 64) {
                throw new \InvalidArgumentException('blake2b: unsupported length');
            }

            $add = static function (array $a, array $b): array {
                $lo = $a[1] + $b[1];

                return [($a[0] + $b[0] + ($lo >> 32)) & 0xffffffff, $lo & 0xffffffff];
            };
            $rotr = static function (array $x, int $n): array {
                if ($n === 32) {
                    return [$x[1], $x[0]];
                }

                if ($n > 32) {
                    $x = [$x[1], $x[0]];
                    $n -= 32;
                }

                return [
                    (($x[0] >> $n) | ($x[1] << (32 - $n))) & 0xffffffff,
                    (($x[1] >> $n) | ($x[0] << (32 - $n))) & 0xffffffff,
                ];
            };
            $xor = static fn (array $a, array $b): array => [$a[0] ^ $b[0], $a[1] ^ $b[1]];

            $h = $iv;
            $h[0] = $xor($h[0], [0, 0x01010000 ^ $outlen]);

            $block = str_pad($message, 128, "\0");
            $m = [];

            for ($i = 0; $i < 16; $i++) {
                $w = unpack('V2', substr($block, $i * 8, 8));
                $m[$i] = [$w[2], $w[1]];
            }

            $v = array_merge($h, $iv);
            $v[12] = $xor($v[12], [0, $length]);
            $v[14] = $xor($v[14], [0xffffffff, 0xffffffff]);

            for ($r = 0; $r < 12; $r++) {
                $s = $sigma[$r % 10];

                foreach ([[0, 4, 8, 12], [1, 5, 9, 13], [2, 6, 10, 14], [3, 7, 11, 15], [0, 5, 10, 15], [1, 6, 11, 12], [2, 7, 8, 13], [3, 4, 9, 14]] as $g => [$a, $b, $c, $d]) {
                    $v[$a] = $add($add($v[$a], $v[$b]), $m[$s[2 * $g]]);
                    $v[$d] = $rotr($xor($v[$d], $v[$a]), 32);
                    $v[$c] = $add($v[$c], $v[$d]);
                    $v[$b] = $rotr($xor($v[$b], $v[$c]), 24);
                    $v[$a] = $add($add($v[$a], $v[$b]), $m[$s[2 * $g + 1]]);
                    $v[$d] = $rotr($xor($v[$d], $v[$a]), 16);
                    $v[$c] = $add($v[$c], $v[$d]);
                    $v[$b] = $rotr($xor($v[$b], $v[$c]), 63);
                }
            }

            $out = '';

            for ($i = 0; $i < 8; $i++) {
                $word = $xor($xor($h[$i], $v[$i]), $v[$i + 8]);
                $out .= pack('V2', $word[1], $word[0]);
            }

            return substr($out, 0, $outlen);
        }

        /**
         * Ждущие оплаты в Nano квитанции, созданные после $since, с номером больше $afterId:
         * с суммой (nano-expect:) или с хешем перевода, зачисление которого сорвалось.
         */
        protected function waitingInvoices(int $since, int $afterId = 0): array
        {
            global $db;

            if (!is_object($db)) {
                return [];
            }

            $rows = $db->super_query(
                "SELECT invoice_id, invoice_date_creat, invoice_payer_requisites
                   FROM " . USERPREFIX . "_billing_invoice
                  WHERE invoice_date_pay = 0
                    AND invoice_paysys = 'nano'
                    AND (invoice_payer_requisites LIKE '" . self::PENDING . "%' OR CHAR_LENGTH(invoice_payer_requisites) = 64)
                    AND invoice_date_creat >= " . intval($since) . "
                    AND invoice_id > " . intval($afterId) . "
               ORDER BY invoice_id ASC
                  LIMIT " . self::INVOICE_PAGE,
                true
            );

            return is_array($rows) ? $rows : [];
        }

        /** Записан ли хеш перевода в какой-нибудь квитанции, кроме $exceptId. */
        protected function hashUsed(string $hash, int $exceptId = 0): bool
        {
            global $db;

            if (!is_object($db)) {
                return true;
            }

            $row = $db->super_query(
                "SELECT invoice_id FROM " . USERPREFIX . "_billing_invoice
                  WHERE invoice_payer_requisites = '" . $db->safesql($hash) . "'
                    AND invoice_id <> " . intval($exceptId) . " LIMIT 1"
            );

            return !empty($row['invoice_id']);
        }

        /**
         * Суммы других неоплаченных квитанций Nano.
         *
         * @return array<int, int> сумма в миллионных => наименьший номер квитанции с ней
         */
        protected function takenAmounts(int $exceptId): array
        {
            global $db;

            if (!is_object($db)) {
                return [];
            }

            $rows = $db->super_query(
                "SELECT invoice_id, invoice_payer_requisites FROM " . USERPREFIX . "_billing_invoice
                  WHERE invoice_date_pay = 0
                    AND invoice_paysys = 'nano'
                    AND invoice_payer_requisites LIKE '" . self::PENDING . "%'
                    AND invoice_id <> " . intval($exceptId) . "
               ORDER BY invoice_id ASC",
                true
            );

            $taken = [];

            foreach (is_array($rows) ? $rows : [] as $row) {
                $micro = self::pendingMicro((string) $row['invoice_payer_requisites']);

                if ($micro !== null && !isset($taken[$micro])) {
                    $taken[$micro] = (int) $row['invoice_id'];
                }
            }

            return $taken;
        }

        /** Запоминает сумму квитанции и способ оплаты, пока квитанция не оплачена. */
        protected function rememberAmount(int $id, int $micro): void
        {
            global $db;

            if (!is_object($db)) {
                return;
            }

            $db->query(
                "UPDATE " . USERPREFIX . "_billing_invoice
                    SET invoice_paysys = 'nano', invoice_payer_requisites = '" . self::PENDING . $micro . "'
                  WHERE invoice_id = " . intval($id) . " AND invoice_date_pay = 0"
            );
        }

        protected static function paymentConfig(): array
        {
            $file = MODULE_DATA . '/payment.nano.php';

            return file_exists($file) ? (array) include $file : [];
        }

        private function call(array $config, array $request): array
        {
            if (is_callable($this->rpc)) {
                return (array) (($this->rpc)($request) ?? []);
            }

            $node = trim((string) ($config['node'] ?? '')) ?: self::DEFAULT_NODE;

            if (!preg_match('~^https?://~i', $node) || !function_exists('curl_init')) {
                return [];
            }

            $curl = curl_init($node);

            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($request),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_USERAGENT => 'dle-billing-nano',
            ]);

            $body = curl_exec($curl);
            $code = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);

            if ($body === false || $code !== 200) {
                return [];
            }

            $json = json_decode((string) $body, true);

            return is_array($json) && !isset($json['error']) ? $json : [];
        }
    }
}

$Paysys = new Nano;

return $Paysys;
