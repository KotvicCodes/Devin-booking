<?php

namespace App\Services;

use App\Models\Booking;
use App\Settings\GeneralSettings;
use App\Support\BankAccount;
use Defr\QRPlatba\QRPlatba;

/** What a guest needs to pay the deposit. */
final class PaymentInstructions
{
    private function __construct(
        public readonly int $amount,
        public readonly string $account,
        public readonly string $variableSymbol,
    ) {}

    /** Null when nothing is due, or when no valid bank account is set up yet. */
    public static function for(Booking $booking): ?self
    {
        if ($booking->remainingDeposit() === 0 || ! self::accountIsConfigured()) {
            return null;
        }

        $settings = app(GeneralSettings::class);

        return new self($booking->remainingDeposit(), "{$settings->bank_account_number}/{$settings->bank_code}", $booking->variable_symbol);
    }

    public static function accountIsConfigured(): bool
    {
        $settings = app(GeneralSettings::class);

        return BankAccount::isValidNumber($settings->bank_account_number) && BankAccount::isValidBankCode($settings->bank_code);
    }

    /** The "QR Platba" text. Guest input stays out of it: a "*" in a name could change the payment. */
    public function qrText(): string
    {
        return (string) $this->qr();
    }

    public function qrPng(): string
    {
        return base64_decode(explode(',', $this->qr()->getDataUri(), 2)[1]);
    }

    private function qr(): QRPlatba
    {
        return (new QRPlatba)
            ->setAccount($this->account)
            ->setAmount($this->amount)
            ->setVariableSymbol($this->variableSymbol)
            ->setMessage('Zaloha chata Devin')
            ->setCurrency('CZK');
    }
}
