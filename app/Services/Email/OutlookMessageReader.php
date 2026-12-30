<?php

namespace App\Services\Email;

use RuntimeException;

/**
 * Reads the parts of an Outlook .msg file the app needs. A .msg is a small file system (Microsoft's
 * Compound File format, MS-CFB): each folder is the message, a recipient or an attachment, and
 * each file in it holds one property, named by its id and type (MS-OXMSG).
 *
 * @phpstan-type OutlookPerson array{name: string, email: string}
 * @phpstan-type OutlookMessage array{
 *     message_id: string, subject: string, headers: string, from: OutlookPerson,
 *     to: list<OutlookPerson>, cc: list<OutlookPerson>, sent_at: int|null, text: string,
 *     html: string, attachments: list<array{name: string, content: string}>
 * }
 */
class OutlookMessageReader
{
    /**
     * The first bytes of every .msg file.
     */
    private const SIGNATURE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    /**
     * Sector numbers from here up are markers (end of chain, free), not real sectors.
     */
    private const LAST_SECTOR = 0xFFFFFFFA;

    /**
     * How many times its own size a file may make us read. A normal file needs about two; one
     * crafted to point at the same data over and over would otherwise use up the memory.
     */
    private const READ_LIMIT = 4;

    private const PROPERTY_TABLE = '__properties_version1.0';

    private const MESSAGE_HEADER = 32;

    private const EMBEDDED_MESSAGE_HEADER = 24;

    private const CHILD_HEADER = 8;

    private string $raw = '';

    private int $sectorSize = 512;

    private int $miniSectorSize = 64;

    private int $miniStreamCutoff = 4096;

    private string $miniStream = '';

    private int $bytesLeft = 0;

    /** @var list<int> */
    private array $fat = [];

    /** @var list<int> */
    private array $miniFat = [];

    /** @var list<array{name: string, left: int, right: int, child: int, start: int, size: int}> */
    private array $entries = [];

    public function supports(string $raw): bool
    {
        return str_starts_with($raw, self::SIGNATURE);
    }

    /**
     * @return OutlookMessage
     *
     * @throws RuntimeException when the file is damaged or is not an email
     */
    public function read(string $raw): array
    {
        try {
            $this->open($raw);

            return $this->message(0, self::MESSAGE_HEADER);
        } finally {
            $this->raw = $this->miniStream = '';
            $this->fat = $this->miniFat = $this->entries = [];
        }
    }

    /**
     * Attachments of an attached email are left out, so a file can't nest without end.
     *
     * @return OutlookMessage
     */
    private function message(int $folder, int $headerSize, bool $withAttachments = true): array
    {
        $files = $this->children($folder);

        if (! isset($files[self::PROPERTY_TABLE])) {
            throw new RuntimeException('This Outlook file does not contain an email.');
        }

        $values = $this->fixedValues($files, $headerSize);
        $codepage = $values[0x3FFD] ?? 1252;
        $sentAt = $values[0x0039] ?? $values[0x0E06] ?? 0;
        $people = [1 => [], 2 => []];
        $attachments = [];

        foreach ($files as $name => $entry) {
            if (str_starts_with($name, '__recip_version1.0_')) {
                $recipient = $this->children($entry);
                $type = ($this->fixedValues($recipient, self::CHILD_HEADER)[0x0C15] ?? 1) & 0xF;

                if (isset($people[$type])) {
                    $people[$type][] = [
                        'name' => $this->text($recipient, $codepage, 0x3001),
                        'email' => $this->text($recipient, $codepage, 0x39FE, 0x3003),
                    ];
                }
            }

            if ($withAttachments && str_starts_with($name, '__attach_version1.0_')) {
                $attachment = $this->attachment($this->children($entry), $codepage);

                if ($attachment !== null) {
                    $attachments[] = $attachment;
                }
            }
        }

        return [
            'message_id' => $this->text($files, $codepage, 0x1035),
            'subject' => $this->text($files, $codepage, 0x0037),
            'headers' => $this->text($files, $codepage, 0x007D),
            'from' => [
                'name' => $this->text($files, $codepage, 0x0C1A, 0x0042),
                'email' => $this->text($files, $codepage, 0x5D01, 0x5D02, 0x0C1F),
            ],
            'to' => $people[1],
            'cc' => $people[2],
            // Windows counts 100-nanosecond steps from 1601.
            'sent_at' => $sentAt > 0 ? intdiv($sentAt, 10_000_000) - 11_644_473_600 : null,
            'text' => $this->text($files, $codepage, 0x1000),
            'html' => $this->text($files, $values[0x3FDE] ?? $codepage, 0x1013),
            'attachments' => $attachments,
        ];
    }

    /**
     * An attached email has no file of its own inside a .msg, so it is given as readable text.
     *
     * @param  array<string, int>  $files
     * @return array{name: string, content: string}|null
     */
    private function attachment(array $files, int $codepage): ?array
    {
        $name = $this->text($files, $codepage, 0x3707, 0x3704, 0x3001);

        if (isset($files['__substg1.0_37010102'])) {
            return ['name' => $name, 'content' => $this->contents($files['__substg1.0_37010102'])];
        }

        $folder = $files['__substg1.0_3701000D'] ?? null;

        if ($folder === null || ! isset($this->children($folder)[self::PROPERTY_TABLE])) {
            return null;
        }

        $email = $this->message($folder, self::EMBEDDED_MESSAGE_HEADER, withAttachments: false);
        $people = fn (array $list): string => implode(', ', array_map(fn (array $person): string => trim("{$person['name']} <{$person['email']}>"), $list));

        return [
            'name' => ($email['subject'] ?: $name ?: 'Attached email').'.txt',
            'content' => implode("\n", [
                'From: '.$people([$email['from']]),
                'To: '.$people($email['to']),
                'Cc: '.$people($email['cc']),
                'Sent: '.($email['sent_at'] === null ? '' : gmdate('Y-m-d H:i', $email['sent_at']).' UTC'),
                'Subject: '.$email['subject'],
                '',
                $email['text'] !== '' ? $email['text'] : strip_tags($email['html']),
            ]),
        ];
    }

    /**
     * The first of these properties that has text, as UTF-8.
     *
     * @param  array<string, int>  $files
     */
    private function text(array $files, int $codepage, int ...$ids): string
    {
        foreach ($ids as $id) {
            $prefix = sprintf('__substg1.0_%04X', $id);

            if (isset($files[$prefix.'001F'])) {
                $text = mb_convert_encoding($this->contents($files[$prefix.'001F']), 'UTF-8', 'UTF-16LE');
            } else {
                $entry = $files[$prefix.'001E'] ?? $files[$prefix.'0102'] ?? null;
                $text = $entry === null ? '' : $this->decode($this->contents($entry), $codepage);
            }

            $text = trim((string) $text, "\0");

            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }

    private function decode(string $bytes, int $codepage): string
    {
        $charset = match (true) {
            $codepage === 65001 => 'UTF-8',
            $codepage === 20127 => 'ASCII',
            $codepage >= 28591 && $codepage <= 28605 => 'ISO-8859-'.($codepage - 28590),
            default => 'CP'.$codepage,
        };

        $text = @iconv($charset, 'UTF-8', $bytes);

        if ($text !== false) {
            return $text;
        }

        return mb_check_encoding($bytes, 'UTF-8') ? $bytes : (string) mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
    }

    /**
     * Numbers and dates, which sit in the folder's property table rather than in files.
     *
     * @param  array<string, int>  $files
     * @return array<int, int>
     */
    private function fixedValues(array $files, int $headerSize): array
    {
        if (! isset($files[self::PROPERTY_TABLE])) {
            return [];
        }

        $values = [];
        foreach (str_split(substr($this->contents($files[self::PROPERTY_TABLE]), $headerSize), 16) as $row) {
            if (strlen($row) < 16) {
                continue;
            }

            $id = $this->number($row, 2, 2);
            match ($this->number($row, 0, 2)) {
                0x0003 => $values[$id] = $this->number($row, 8, 4),
                0x0040 => $values[$id] = $this->number($row, 8, 8),
                default => null,
            };
        }

        return $values;
    }

    private function open(string $raw): void
    {
        if (! $this->supports($raw) || strlen($raw) < 512) {
            throw new RuntimeException('This is not an Outlook file.');
        }

        $sectorShift = $this->number($raw, 30, 2);
        if (! in_array($sectorShift, [9, 12], true) || $this->number($raw, 32, 2) !== 6) {
            throw new RuntimeException('This Outlook file is damaged.');
        }

        $this->raw = $raw;
        $this->bytesLeft = strlen($raw) * self::READ_LIMIT;
        $this->sectorSize = 1 << $sectorShift;
        $this->miniStreamCutoff = $this->number($raw, 56, 4);
        $this->miniStream = '';
        $this->entries = [];

        $this->fat = $this->fat();
        $this->miniFat = $this->numbers($this->chain($this->number($raw, 60, 4)));

        foreach (str_split($this->chain($this->number($raw, 48, 4)), 128) as $entry) {
            if (strlen($entry) < 128) {
                break;
            }

            $nameLength = max(0, min(64, $this->number($entry, 64, 2)) - 2);
            $this->entries[] = [
                'name' => (string) mb_convert_encoding(substr($entry, 0, $nameLength), 'UTF-8', 'UTF-16LE'),
                'left' => $this->number($entry, 68, 4),
                'right' => $this->number($entry, 72, 4),
                'child' => $this->number($entry, 76, 4),
                'start' => $this->number($entry, 116, 4),
                'size' => $this->number($entry, 120, 4),
            ];
        }

        if ($this->entries === []) {
            throw new RuntimeException('This Outlook file is damaged.');
        }

        $this->miniStream = $this->chain($this->entries[0]['start']);
    }

    /**
     * The table that says which sector follows which. Its own sectors are listed in the header,
     * and for large files in further list sectors chained from there.
     *
     * @return list<int>
     */
    private function fat(): array
    {
        $sectors = $this->numbers(substr($this->raw, 76, 436));
        $next = $this->number($this->raw, 68, 4);
        $seen = [];

        while ($next < self::LAST_SECTOR && ! isset($seen[$next])) {
            $seen[$next] = true;
            $list = $this->numbers($this->sector($next));
            $next = (int) array_pop($list);
            array_push($sectors, ...$list);
        }

        $table = '';
        foreach (array_unique($sectors) as $sector) {
            if ($sector < self::LAST_SECTOR) {
                $table .= $this->sector($sector);
            }
        }

        return $this->numbers($table);
    }

    private function spend(int $bytes): void
    {
        $this->bytesLeft -= $bytes;

        if ($this->bytesLeft < 0) {
            throw new RuntimeException('This Outlook file is damaged.');
        }
    }

    private function sector(int $number): string
    {
        $this->spend($this->sectorSize);
        $sector = substr($this->raw, ($number + 1) * $this->sectorSize, $this->sectorSize);

        if ($sector === '') {
            throw new RuntimeException('This Outlook file is cut short.');
        }

        return $sector;
    }

    private function chain(int $sector): string
    {
        $data = [];

        while ($sector < self::LAST_SECTOR) {
            if (isset($data[$sector])) {
                throw new RuntimeException('This Outlook file is damaged.');
            }

            $data[$sector] = $this->sector($sector);
            $sector = $this->fat[$sector] ?? self::LAST_SECTOR;
        }

        return implode('', $data);
    }

    /**
     * Small files are packed together in one shared stream with a table of its own.
     */
    private function contents(int $entry): string
    {
        ['start' => $sector, 'size' => $size] = $this->entries[$entry];

        if ($size >= $this->miniStreamCutoff) {
            return substr($this->chain($sector), 0, $size);
        }

        $data = [];
        while ($size > 0 && $sector < self::LAST_SECTOR) {
            if (isset($data[$sector])) {
                throw new RuntimeException('This Outlook file is damaged.');
            }

            $this->spend($this->miniSectorSize);
            $data[$sector] = substr($this->miniStream, $sector * $this->miniSectorSize, $this->miniSectorSize);
            $sector = $this->miniFat[$sector] ?? self::LAST_SECTOR;
        }

        return substr(implode('', $data), 0, $size);
    }

    /**
     * What a folder holds, by name. The format links siblings as a binary tree.
     *
     * @return array<string, int>
     */
    private function children(int $folder): array
    {
        $found = [];
        $seen = [];
        $queue = [$this->entries[$folder]['child']];

        while ($queue !== []) {
            $index = array_pop($queue);

            if (isset($seen[$index]) || ! isset($this->entries[$index])) {
                continue;
            }

            $this->spend(128);
            $seen[$index] = true;
            $entry = $this->entries[$index];
            $found[$entry['name']] = $index;
            array_push($queue, $entry['left'], $entry['right']);
        }

        ksort($found);

        return $found;
    }

    private function number(string $bytes, int $offset, int $length): int
    {
        $format = match ($length) {
            2 => 'v',
            4 => 'V',
            default => 'P',
        };
        $number = unpack($format, str_pad(substr($bytes, $offset, $length), $length, "\0"));

        return is_array($number) && is_int($number[1]) ? $number[1] : 0;
    }

    /**
     * @return list<int>
     */
    private function numbers(string $bytes): array
    {
        $length = intdiv(strlen($bytes), 4) * 4;

        /** @var array<int, int> $numbers */
        $numbers = $length === 0 ? [] : (unpack('V*', substr($bytes, 0, $length)) ?: []);

        return array_values($numbers);
    }
}
