<?php

namespace App\Support;

use Illuminate\Support\Facades\Crypt;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class NotificationMailer
{
    public function send(array $settings, string $subject, string $body, string $id): void
    {
        $transport = $this->transport($settings);
        try {
            $message = (new Email())
                ->from(new Address($settings['from_address'], $settings['from_name'] ?? ''))
                ->to(...array_map(fn (string $email) => new Address($email), $settings['recipients']))
                ->subject($subject)->text($body);
            $message->getHeaders()->addIdHeader('Message-ID', $id.'@notifications.arcane.invalid');
            $transport->send($message);
        } finally {
            try { $transport->stop(); } catch (\Throwable) { /* Delivery result is authoritative. */ }
        }
    }

    public function transport(array $settings): EsmtpTransport
    {
        $host = $settings['host'];
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $host = '['.$host.']';
        }
        $transport = new EsmtpTransport($host, (int) $settings['port'], $settings['encryption'] === 'smtps');
        $transport->setAutoTls($settings['encryption'] === 'starttls')
            ->setRequireTls($settings['encryption'] !== 'none');
        $transport->getStream()->setTimeout(10)->setStreamOptions(['ssl' => [
            'verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ]]);
        if (! empty($settings['username'])) {
            $transport->setUsername($settings['username']);
            $transport->setPassword($settings['smtp_password'] === null ? '' : Crypt::decryptString($settings['smtp_password']));
        }

        return $transport;
    }
}
