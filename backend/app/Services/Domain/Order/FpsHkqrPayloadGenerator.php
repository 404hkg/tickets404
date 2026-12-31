<?php

namespace HiEvents\Services\Domain\Order;

use HiEvents\Exceptions\ResourceConflictException;

class FpsHkqrPayloadGenerator
{
    public function generate(
        string $proxyType,
        string $proxyValue,
        string $amount,
        string $reference,
        ?string $payeeName,
    ): string {
        $proxyTag = match ($proxyType) {
            'FPS_ID' => '02',
            'PHONE' => '03',
            'EMAIL' => '04',
            default => throw new ResourceConflictException(__('Unsupported FPS proxy type')),
        };
        $proxy = trim($proxyValue);

        if ($proxyType === 'PHONE') {
            $digits = preg_replace('/\D+/', '', $proxy);
            $digits = preg_replace('/^852/', '', $digits);
            $proxy = '+852-'.$digits;
        }

        if (
            $proxy === ''
            || strlen($proxy) > 99
            || ($proxyType === 'FPS_ID' && ! preg_match('/^\d+$/', $proxy))
            || ($proxyType === 'PHONE' && ! preg_match('/^\+852-\d{8}$/', $proxy))
            || ($proxyType === 'EMAIL' && ! filter_var($proxy, FILTER_VALIDATE_EMAIL))
        ) {
            throw new ResourceConflictException(__('The FPS proxy value is invalid'));
        }

        if (! preg_match('/^\d+\.\d{2}$/', $amount) || (float) $amount <= 0) {
            throw new ResourceConflictException(__('The FPS amount is invalid'));
        }

        if ($reference === '' || strlen($reference) > 25) {
            throw new ResourceConflictException(__('The FPS payment reference is invalid'));
        }

        $name = preg_replace('/[^A-Za-z0-9 ]/', '', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $payeeName ?? '') ?: '');
        $name = substr(trim($name), 0, 25);
        $name = $name !== '' ? $name : 'NA';

        $merchantAccount = $this->tlv('00', 'hk.com.hkicl').$this->tlv($proxyTag, $proxy);
        $additionalData = $this->tlv('01', $reference);
        $payload = $this->tlv('00', '01')
            .$this->tlv('01', '12')
            .$this->tlv('26', $merchantAccount)
            .$this->tlv('52', '0000')
            .$this->tlv('53', '344')
            .$this->tlv('54', $amount)
            .$this->tlv('58', 'HK')
            .$this->tlv('59', $name)
            .$this->tlv('60', 'HK')
            .$this->tlv('62', $additionalData)
            .'6304';

        return $payload.strtoupper(str_pad(dechex($this->crc16($payload)), 4, '0', STR_PAD_LEFT));
    }

    public function crc16(string $payload): int
    {
        $crc = 0xFFFF;

        foreach (str_split($payload) as $character) {
            $crc ^= ord($character) << 8;

            for ($bit = 0; $bit < 8; $bit++) {
                $crc = ($crc & 0x8000) !== 0
                    ? (($crc << 1) ^ 0x1021) & 0xFFFF
                    : ($crc << 1) & 0xFFFF;
            }
        }

        return $crc;
    }

    private function tlv(string $tag, string $value): string
    {
        $length = strlen($value);

        if ($length > 99) {
            throw new ResourceConflictException(__('The FPS payment value is too long'));
        }

        return $tag.str_pad((string) $length, 2, '0', STR_PAD_LEFT).$value;
    }
}
