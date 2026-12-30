<?php

namespace App\Services\Email;

use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use ZBateson\MailMimeParser\Header\AddressHeader;
use ZBateson\MailMimeParser\IMessage;
use ZBateson\MailMimeParser\Message;

/**
 * Reads a saved email (.eml, or Outlook's .msg) into the plain values the app stores and shows. The
 * body is reduced to text on purpose: nothing from the sender's HTML (scripts, tracking images) ever
 * reaches the page, and the untouched original stays available as a download.
 *
 * @phpstan-import-type OutlookMessage from OutlookMessageReader
 *
 * @phpstan-type EmailAddress array{name: string, email: string}
 * @phpstan-type ParsedEmail array{
 *     message_id: string, subject: string, from: list<EmailAddress>, to: list<EmailAddress>,
 *     cc: list<EmailAddress>, sent_at: string|null, text: string,
 *     attachments: list<array{name: string, size: int}>
 * }
 */
class EmailFileParser
{
    public function __construct(private readonly OutlookMessageReader $outlookReader) {}

    public function isOutlook(string $raw): bool
    {
        return $this->outlookReader->supports($raw);
    }

    /**
     * @return ParsedEmail
     */
    public function parse(string $raw): array
    {
        if ($this->isOutlook($raw)) {
            return $this->parseOutlook($raw);
        }

        $message = Message::from($raw, false);
        $from = $this->addresses($message, 'From');

        if ($from === []) {
            throw ValidationException::withMessages(['file' => 'This file could not be read as an email.']);
        }

        $attachments = [];
        foreach ($message->getAllAttachmentParts() as $index => $part) {
            $attachments[] = [
                'name' => $this->attachmentName($part->getFilename(), $index),
                'size' => strlen((string) $part->getContent()),
            ];
        }

        return [
            'message_id' => $this->messageId((string) $message->getHeaderValue('Message-ID')),
            'subject' => $this->clean((string) $message->getHeaderValue('Subject')) ?: '(No subject)',
            'from' => $from,
            'to' => $this->addresses($message, 'To'),
            'cc' => $this->addresses($message, 'Cc'),
            'sent_at' => $this->sentAt((string) $message->getHeaderValue('Date')),
            'text' => $this->body((string) $message->getTextContent(), (string) $message->getHtmlContent()),
            'attachments' => $attachments,
        ];
    }

    /**
     * One attachment's decoded content, by its position in parse()'s attachments list.
     *
     * @return array{name: string, content: string}|null
     */
    public function attachment(string $raw, int $index): ?array
    {
        if ($this->isOutlook($raw)) {
            $attachment = $this->readOutlook($raw)['attachments'][$index] ?? null;

            return $attachment === null ? null : [
                'name' => $this->attachmentName($attachment['name'], $index),
                'content' => $attachment['content'],
            ];
        }

        $message = Message::from($raw, false);
        $part = array_values($message->getAllAttachmentParts())[$index] ?? null;

        return $part === null ? null : [
            'name' => $this->attachmentName($part->getFilename(), $index),
            'content' => (string) $part->getContent(),
        ];
    }

    /**
     * @return ParsedEmail
     */
    private function parseOutlook(string $raw): array
    {
        $outlook = $this->readOutlook($raw);
        // Outlook keeps the internet headers of received emails, which fill in what it left out.
        $headers = Message::from($outlook['headers']."\r\n\r\n", false);

        $attachments = [];
        foreach ($outlook['attachments'] as $index => $attachment) {
            $attachments[] = [
                'name' => $this->attachmentName($attachment['name'], $index),
                'size' => strlen($attachment['content']),
            ];
        }

        $from = $this->outlookAddresses([$outlook['from']]);
        if (($from[0]['email'] ?? '') === '') {
            $from = $this->addresses($headers, 'From') ?: $from;
        }

        return [
            'message_id' => $this->messageId($outlook['message_id'] ?: (string) $headers->getHeaderValue('Message-ID')),
            'subject' => $this->clean($outlook['subject']) ?: '(No subject)',
            'from' => $from ?: [['name' => 'Unknown sender', 'email' => '']],
            'to' => $this->outlookAddresses($outlook['to']),
            'cc' => $this->outlookAddresses($outlook['cc']),
            'sent_at' => $outlook['sent_at'] === null
                ? $this->sentAt((string) $headers->getHeaderValue('Date'))
                : Carbon::createFromTimestampUTC($outlook['sent_at'])->toIso8601String(),
            'text' => $this->body($outlook['text'], $outlook['html']),
            'attachments' => $attachments,
        ];
    }

    /**
     * @return OutlookMessage
     */
    private function readOutlook(string $raw): array
    {
        try {
            return $this->outlookReader->read($raw);
        } catch (RuntimeException) {
            throw ValidationException::withMessages(['file' => 'This file could not be read as an email.']);
        }
    }

    /**
     * People on the same Exchange server can come with an internal "/O=…" path instead of an email
     * address. That path means nothing to a reader, so only their name is kept.
     *
     * @param  list<EmailAddress>  $addresses
     * @return list<EmailAddress>
     */
    private function outlookAddresses(array $addresses): array
    {
        $people = [];
        foreach ($addresses as $address) {
            $email = $this->clean($address['email']);
            $email = str_contains($email, '@') ? $email : '';
            $name = $this->clean($address['name']);

            if ($email !== '' || $name !== '') {
                $people[] = ['name' => $name, 'email' => $email];
            }
        }

        return $people;
    }

    /**
     * Without angle brackets, so the same email matches whichever format it was saved in.
     */
    private function messageId(string $messageId): string
    {
        return trim($this->clean($messageId), '<>');
    }

    /**
     * @return list<EmailAddress>
     */
    private function addresses(IMessage $message, string $headerName): array
    {
        $header = $message->getHeader($headerName);

        if (! $header instanceof AddressHeader) {
            return [];
        }

        $addresses = [];
        foreach ($header->getAddresses() as $address) {
            $email = $this->clean((string) $address->getEmail());

            if ($email !== '') {
                $addresses[] = ['name' => $this->clean((string) $address->getName()), 'email' => $email];
            }
        }

        return $addresses;
    }

    private function sentAt(string $date): ?string
    {
        if (trim($date) === '') {
            return null;
        }

        try {
            return Carbon::parse($date)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    private function body(string $text, string $html): string
    {
        return trim($text) !== '' ? $this->clean($text) : $this->clean($this->htmlToText($html));
    }

    private function htmlToText(string $html): string
    {
        $html = preg_replace('#<(style|script|head)\b[^>]*>.*?</\1>#is', '', $html) ?? '';
        $html = preg_replace('/\s+/u', ' ', $html) ?? $html;
        $html = preg_replace('#<br\s*/?>|</(p|div|tr|li|h[1-6]|blockquote)>#i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return preg_replace("/[ \t]*\n[ \t]*(\n[ \t]*)+/", "\n\n", $text) ?? $text;
    }

    /**
     * Names never carry path separators, which a download response rejects.
     */
    private function attachmentName(?string $filename, int $index): string
    {
        $name = $this->clean(str_replace(['/', '\\'], '-', (string) $filename));

        return $name !== '' ? $name : 'attachment-'.($index + 1);
    }

    /**
     * Postgres JSON columns reject NUL characters and invalid UTF-8.
     */
    private function clean(string $value): string
    {
        return trim(str_replace("\0", '', mb_scrub($value, 'UTF-8')));
    }
}
