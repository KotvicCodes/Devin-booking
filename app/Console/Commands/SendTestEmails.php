<?php

namespace App\Console\Commands;

use App\Mail\AdminAlertMail;
use App\Mail\BookingCancelled;
use App\Mail\BookingCancelledNotPaid;
use App\Mail\BookingCreatedConfirmation;
use App\Mail\BookingUpdated;
use App\Mail\DepositFullReceived;
use App\Mail\DepositUnderpaid;
use App\Mail\PaymentWarning;
use App\Mail\SystemCrashNotice;
use App\Models\Booking;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class SendTestEmails extends Command
{
    protected $signature = 'app:send-test-emails {email : The address that receives the test e-mails}';

    protected $description = 'Sends one of every system e-mail for visual inspection and SMTP verification';

    public function handle(): int
    {
        $pending = $this->sample();
        $partlyPaid = $this->sample(['paid_amount' => 500]);
        $paid = $this->sample(['paid_amount' => 1280, 'status' => Booking::DEPOSIT_PAID]);
        $cancelled = $this->sample(['status' => Booking::CANCELLED]);

        $mails = [
            new BookingCreatedConfirmation($pending),
            new BookingUpdated($pending),
            new PaymentWarning($pending),
            new DepositUnderpaid($partlyPaid),
            new DepositFullReceived($paid),
            new BookingCancelled($cancelled),
            new BookingCancelledNotPaid($cancelled),
            new AdminAlertMail('Zkušební upozornění', ['Takhle vypadá upozornění pro správce.']),
            new SystemCrashNotice('RuntimeException', 'app/Example.php:1', 'Zkušební chyba'),
        ];

        foreach ($mails as $mail) {
            $this->line('Odesílám '.class_basename($mail).'…');
            Mail::to($this->argument('email'))->send($mail);
        }

        $this->info('Všechny zkušební e-maily byly odeslány.');

        return self::SUCCESS;
    }

    /** A made-up booking that is never saved, so nothing can be left behind in the database. */
    private function sample(array $attributes = []): Booking
    {
        return (new Booking)->forceFill($attributes + [
            'id' => 0,
            'customer_name' => 'Jana Zkušební',
            'customer_email' => $this->argument('email'),
            'start_date' => today()->addDays(30),
            'end_date' => today()->addDays(32),
            'graduate_count' => 2,
            'dog_count' => 1,
            'total_price' => 6400,
            'deposit_amount' => 1280,
            'variable_symbol' => '26129999',
            'payment_due_at' => now()->addDays(14)->endOfDay(),
        ]);
    }
}
