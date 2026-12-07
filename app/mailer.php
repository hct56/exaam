<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\Exception as MailerException;
use PHPMailer\PHPMailer\PHPMailer;

function deliverEmail(
    string $recipient,
    string $subject,
    string $body,
    string $senderEmail,
    string $senderName
): void {
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL) || !filter_var($senderEmail, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('The sender or recipient email address is invalid.');
    }

    $mailer = new PHPMailer(true);
    $mailer->CharSet = PHPMailer::CHARSET_UTF8;

    try {
        $mailer->setFrom($senderEmail, $senderName);
        $mailer->addAddress($recipient);
        $mailer->Subject = $subject;
        $mailer->Body = $body;
        $mailer->isHTML(false);
        $mailer->preSend();
    } catch (MailerException $exception) {
        error_log('Gmail message formatting failed: ' . $exception->getMessage());
        throw new RuntimeException('The message could not be prepared for Gmail.');
    }

    try {
        $payload = json_encode(
            ['raw' => googleBase64Url($mailer->getSentMIMEMessage())],
            JSON_THROW_ON_ERROR
        );
    } catch (JsonException $exception) {
        throw new RuntimeException('The message could not be encoded for Gmail.');
    }

    $response = googleHttpRequest(
        'https://gmail.googleapis.com/gmail/v1/users/me/messages/send',
        'POST',
        [
            'Authorization: Bearer ' . googleAccessToken(),
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        $payload,
        'Gmail message send',
        'Gmail could not send this message. Confirm the Gmail API is enabled and send permission was granted, then sign in again.'
    );

    if (!is_string($response['id'] ?? null) || $response['id'] === '') {
        throw new RuntimeException('Gmail returned no message confirmation. Check Sent before retrying.');
    }
}
