<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Encrypts the payment, mail and AI keys already saved from the admin panel.
 * SettingService reads both forms, so nothing stops working in between; running
 * it twice changes nothing.
 */
return new class extends Migration
{
    private const KEYS = ['razorpayKeySecret', 'razorpayWebhookSecret', 'gmailAppPassword', 'openaiApiKey', 'geminiApiKey'];

    private const MARK = 'enc:';

    public function up(): void
    {
        $this->each(fn (string $v) => str_starts_with($v, self::MARK) ? $v : self::MARK.Crypt::encryptString($v));
    }

    public function down(): void
    {
        $this->each(fn (string $v) => str_starts_with($v, self::MARK) ? Crypt::decryptString(substr($v, strlen(self::MARK))) : $v);
    }

    /** @param callable(string): string $change */
    private function each(callable $change): void
    {
        foreach (DB::table('settings')->whereIn('key', self::KEYS)->get(['id', 'value']) as $row) {
            $value = json_decode((string) $row->value, true)['value'] ?? null;
            if (is_string($value) && $value !== '') {
                DB::table('settings')->where('id', $row->id)->update(['value' => json_encode(['value' => $change($value)])]);
            }
        }
    }
};
