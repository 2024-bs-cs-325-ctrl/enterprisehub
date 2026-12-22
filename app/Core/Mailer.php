<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Outgoing e-mail. XAMPP has no SMTP server, so the default "file" driver
 * writes each message to storage/mail/ as a .eml file that can be opened in
 * any mail client. Swapping in an SMTP driver only changes this class.
 */
final class Mailer
{
    /** @return string path of the written message (file driver) */
    public static function send(string $to, string $subject, string $textBody): string
    {
        $from = Config::get('mail.from');
        $headers = [
            'Date: ' . date(DATE_RFC2822),
            'From: ' . Config::get('app.name') . " <$from>",
            "To: $to",
            'Subject: ' . mb_encode_mimeheader($subject, 'UTF-8'),
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
        ];
        $message = implode("\r\n", $headers) . "\r\n\r\n" . str_replace("\n", "\r\n", $textBody);

        $file = STORAGE_PATH . '/mail/' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.eml';
        file_put_contents($file, $message, LOCK_EX);
        Logger::info('Mail written', ['to' => $to, 'subject' => $subject, 'file' => basename($file)]);
        return $file;
    }
}
