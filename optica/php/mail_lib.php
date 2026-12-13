<?php

/*
|--------------------------------------------------------------------------
| MIME Email & SMTP helper (with PDF attachment support)
|--------------------------------------------------------------------------
| Zero external dependencies so it works directly in XAMPP.
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/mail_config.php';

function buildMimeEmail(
    string $toEmail,
    string $toName,
    string $subject,
    string $textBody,
    string $htmlBody,
    array $attachments = []
): array {
    $boundaryMixed = '=_OpticaMixed_' . bin2hex(random_bytes(12));
    $boundaryAlt = '=_OpticaAlt_' . bin2hex(random_bytes(12));

    $fromName = mb_encode_mimeheader(MAIL_FROM_NAME, 'UTF-8', 'B');
    $toHeaderName = $toName !== '' ? mb_encode_mimeheader($toName, 'UTF-8', 'B') . " <$toEmail>" : $toEmail;
    $encodedSubject = mb_encode_mimeheader($subject, 'UTF-8', 'B');

    $headers = [
        'Date: ' . date('r'),
        "From: $fromName <" . MAIL_FROM_ADDRESS . '>',
        "To: $toHeaderName",
        "Subject: $encodedSubject",
        'MIME-Version: 1.0',
        "Content-Type: multipart/mixed; boundary=\"$boundaryMixed\"",
    ];

    $body = "--$boundaryMixed\r\n";
    $body .= "Content-Type: multipart/alternative; boundary=\"$boundaryAlt\"\r\n\r\n";

    $body .= "--$boundaryAlt\r\n";
    $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
    $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
    $body .= chunk_split(base64_encode($textBody)) . "\r\n";

    $body .= "--$boundaryAlt\r\n";
    $body .= "Content-Type: text/html; charset=UTF-8\r\n";
    $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
    $body .= chunk_split(base64_encode($htmlBody)) . "\r\n";

    $body .= "--$boundaryAlt--\r\n";

    foreach ($attachments as $attachment) {
        $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', $attachment['filename'] ?? 'attachment.pdf');
        $mimeType = $attachment['mime_type'] ?? 'application/pdf';
        $content = $attachment['content'] ?? '';

        $body .= "--$boundaryMixed\r\n";
        $body .= "Content-Type: $mimeType; name=\"$filename\"\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n";
        $body .= "Content-Disposition: attachment; filename=\"$filename\"\r\n\r\n";
        $body .= chunk_split(base64_encode($content)) . "\r\n";
    }

    $body .= "--$boundaryMixed--\r\n";

    return [
        'subject' => $encodedSubject,
        'headers' => $headers,
        'body' => $body,
        'raw' => implode("\r\n", $headers) . "\r\n\r\n" . $body,
    ];
}

function smtpReadResponse($socket): array
{
    $lines = [];
    $code = 0;

    while (($line = fgets($socket, 515)) !== false) {
        $lines[] = rtrim($line, "\r\n");
        if (strlen($line) >= 4 && $line[3] === ' ') {
            $code = (int)substr($line, 0, 3);
            break;
        }
    }

    return [$code, implode("\n", $lines)];
}

function smtpCommand($socket, string $command, array $expectedCodes): void
{
    fwrite($socket, $command . "\r\n");
    [$code, $msg] = smtpReadResponse($socket);

    if (!in_array($code, $expectedCodes, true)) {
        throw new RuntimeException("SMTP error ($code): $msg");
    }
}

function sendViaSmtp(string $toEmail, string $rawMessage): void
{
    $scheme = MAIL_SMTP_ENCRYPTION === 'ssl' ? 'ssl://' : '';
    $socket = @stream_socket_client(
        $scheme . MAIL_SMTP_HOST . ':' . MAIL_SMTP_PORT,
        $errno,
        $errstr,
        MAIL_SMTP_TIMEOUT
    );

    if (!$socket) {
        throw new RuntimeException("SMTP connection failed: $errstr ($errno)");
    }

    stream_set_timeout($socket, MAIL_SMTP_TIMEOUT);

    try {
        [$code, $msg] = smtpReadResponse($socket);
        if ($code !== 220) {
            throw new RuntimeException("SMTP greeting error ($code): $msg");
        }

        $ehloHost = $_SERVER['SERVER_NAME'] ?? 'localhost';
        smtpCommand($socket, "EHLO $ehloHost", [250]);

        if (MAIL_SMTP_ENCRYPTION === 'tls') {
            smtpCommand($socket, 'STARTTLS', [220]);
            if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('Failed to enable STARTTLS.');
            }
            smtpCommand($socket, "EHLO $ehloHost", [250]);
        }

        if (MAIL_SMTP_USERNAME !== '' && !in_array(MAIL_SMTP_ENCRYPTION, ['tls', 'ssl'], true)) {
            throw new RuntimeException('Authenticated SMTP requires TLS or SSL.');
        }
        if (MAIL_SMTP_USERNAME !== '') {
            smtpCommand($socket, 'AUTH LOGIN', [334]);
            smtpCommand($socket, base64_encode(MAIL_SMTP_USERNAME), [334]);
            smtpCommand($socket, base64_encode(MAIL_SMTP_PASSWORD), [235]);
        }

        smtpCommand($socket, 'MAIL FROM:<' . MAIL_FROM_ADDRESS . '>', [250]);
        smtpCommand($socket, 'RCPT TO:<' . $toEmail . '>', [250, 251]);
        smtpCommand($socket, 'DATA', [354]);

        // Dot-stuff lines beginning with "." per RFC 5321
        $stuffed = preg_replace('/^\./m', '..', $rawMessage);
        fwrite($socket, $stuffed . "\r\n.\r\n");

        [$dataCode, $dataMsg] = smtpReadResponse($socket);
        if ($dataCode !== 250) {
            throw new RuntimeException("SMTP DATA error ($dataCode): $dataMsg");
        }

        // DATA was accepted. A closed connection during QUIT must not trigger a retry.
        @fwrite($socket, "QUIT\r\n");
    } finally {
        fclose($socket);
    }
}

function saveOutboxCopy(string $toEmail, string $rawMessage): ?string
{
    $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'outbox';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
        return null;
    }

    $safeEmail = preg_replace('/[^a-zA-Z0-9._-]/', '_', $toEmail);
    $file = $dir . DIRECTORY_SEPARATOR . date('Ymd_His') . '_' . $safeEmail . '_' . bin2hex(random_bytes(3)) . '.eml';

    if (@file_put_contents($file, $rawMessage) === false) {
        return null;
    }

    return 'storage/outbox/' . basename($file);
}

/**
 * Send an email with optional attachments.
 * Returns ['sent' => bool, 'transport' => string, 'outbox_file' => ?string, 'error' => ?string].
 */
function sendOpticaEmail(
    string $toEmail,
    string $toName,
    string $subject,
    string $textBody,
    string $htmlBody,
    array $attachments = []
): array {
    $mime = buildMimeEmail($toEmail, $toName, $subject, $textBody, $htmlBody, $attachments);
    $outboxFile = MAIL_SAVE_OUTBOX_COPY ? saveOutboxCopy($toEmail, $mime['raw']) : null;

    if (MAIL_TRANSPORT === 'outbox') {
        if (!$outboxFile) {
            $outboxFile = saveOutboxCopy($toEmail, $mime['raw']);
        }
        return [
            'sent' => false,
            'transport' => 'outbox',
            'outbox_file' => $outboxFile,
            'error' => $outboxFile ? null : 'Could not write email to outbox.'
        ];
    }

    if (MAIL_TRANSPORT === 'smtp') {
        try {
            sendViaSmtp($toEmail, $mime['raw']);
            return [
                'sent' => true,
                'transport' => 'smtp',
                'outbox_file' => $outboxFile,
                'error' => null
            ];
        } catch (Throwable $e) {
            error_log('Mail SMTP error: ' . $e->getMessage());

            if (MAIL_FALLBACK_TO_OUTBOX) {
                if (!$outboxFile) {
                    $outboxFile = saveOutboxCopy($toEmail, $mime['raw']);
                }
                return [
                    'sent' => false,
                    'transport' => 'outbox_fallback',
                    'outbox_file' => $outboxFile,
                    'error' => $e->getMessage()
                ];
            }

            return [
                'sent' => false,
                'transport' => 'smtp',
                'outbox_file' => $outboxFile,
                'error' => $e->getMessage()
            ];
        }
    }

    // Native PHP mail()
    $headersWithoutToSubject = array_filter(
        $mime['headers'],
        static fn (string $h): bool => stripos($h, 'To:') !== 0 && stripos($h, 'Subject:') !== 0
    );

    $ok = @mail($toEmail, $mime['subject'], $mime['body'], implode("\r\n", $headersWithoutToSubject));

    return [
        'sent' => $ok,
        'transport' => 'mail',
        'outbox_file' => $outboxFile,
        'error' => $ok ? null : 'PHP mail() failed.'
    ];
}
