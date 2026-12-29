<?php

namespace App\Support;

use Closure;
use Illuminate\Validation\Rule;

/**
 * The shop's own layout of its printed bill: a list of lines from top to
 * bottom, each with a kind (`k`), its words (`t`, null = the shop's own
 * details), size (`z` 1-3), bold (`b`), side (`a` L/C/R), and for some what to
 * show in it (`o`) or the link of its QR (`u`). The web panel and the vendor
 * app both print from it.
 */
class BillDesign
{
    /** Lines that may be moved but never left out: a bill needs them. */
    public const REQUIRED = ['name', 'legal', 'gst', 'fssai', 'title', 'info', 'items'];

    /** At most one of each. */
    public const SINGLE = [...self::REQUIRED, 'logo', 'second', 'address', 'phone', 'upi', 'offer', 'wifi', 'social', 'review', 'thanks'];

    /** As many as the shop likes, up to MAX_LINES in all. */
    public const REPEATABLE = ['rule', 'own'];

    /** What can be switched on and off inside a line. */
    public const OPTIONS = ['info' => ['type', 'cust', 'by'], 'items' => ['rate', 'extra', 'count']];

    public const MAX_LINES = 40;

    public const MAX_WORDS = 160;

    /** The logo, black and white, in printer dots. */
    public const LOGO_MAX = 320;

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            // Null puts the standard bill back.
            'design' => ['present', 'nullable', 'array:lines,logo'],
            'design.lines' => ['required_with:design', 'array', 'list', 'max:'.self::MAX_LINES, self::complete(...)],
            'design.lines.*' => ['array:k,t,z,b,a,o,u'],
            'design.lines.*.k' => ['required', 'string', Rule::in([...self::SINGLE, ...self::REPEATABLE])],
            'design.lines.*.t' => ['nullable', 'string', 'max:'.self::MAX_WORDS],
            'design.lines.*.z' => ['required', 'integer', 'between:1,3'],
            'design.lines.*.b' => ['required', 'boolean'],
            'design.lines.*.a' => ['required', Rule::in(['L', 'C', 'R'])],
            'design.lines.*.o' => ['nullable', 'array'],
            'design.lines.*.o.*' => ['boolean'],
            'design.lines.*.u' => ['nullable', 'string', 'max:300', 'url:http,https'],
            'design.logo' => ['nullable', 'array:w,h,bits', self::logoFits(...)],
            'design.logo.w' => ['required_with:design.logo', 'integer', 'between:8,'.self::LOGO_MAX],
            'design.logo.h' => ['required_with:design.logo', 'integer', 'between:1,'.self::LOGO_MAX],
            'design.logo.bits' => ['required_with:design.logo', 'string', 'max:20000'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'design.lines.max' => 'A bill can have up to '.self::MAX_LINES.' lines.',
            'design.lines.*.t.max' => 'Keep each line under '.self::MAX_WORDS.' letters.',
            'design.lines.*.u.url' => 'Enter a full link, starting with https://',
        ];
    }

    /**
     * Only what the bill uses, in one shape.
     *
     * @param  array<string, mixed>  $design
     * @return array{lines: list<array<string, mixed>>, logo: array<string, mixed>|null}
     */
    public static function tidy(array $design): array
    {
        $lines = [];
        foreach ($design['lines'] as $line) {
            $k = $line['k'];
            $words = trim(str_replace("\r", '', (string) ($line['t'] ?? '')));
            // The GST and FSSAI numbers always come from the shop's own settings.
            $tidy = [
                'k' => $k,
                't' => $words === '' || in_array($k, ['gst', 'fssai', 'legal', 'title'], true) ? null : $words,
                'z' => (int) $line['z'],
                'b' => (bool) $line['b'],
                'a' => $line['a'],
            ];
            if (isset(self::OPTIONS[$k])) {
                $tidy['o'] = [];
                foreach (self::OPTIONS[$k] as $option) {
                    $tidy['o'][$option] = (bool) ($line['o'][$option] ?? true);
                }
            }
            if ($k === 'review') {
                $tidy['u'] = $line['u'] ?? null;
            }
            $lines[] = $tidy;
        }

        return ['lines' => $lines, 'logo' => $design['logo'] ?? null];
    }

    private static function complete(string $attribute, mixed $value, Closure $fail): void
    {
        $count = array_count_values(array_filter(array_column((array) $value, 'k'), 'is_string'));
        foreach (self::REQUIRED as $k) {
            if (($count[$k] ?? 0) === 0) {
                $fail('The shop name, GST number, FSSAI number, bill details, items and total must stay on the bill.');

                return;
            }
        }
        foreach (self::SINGLE as $k) {
            if (($count[$k] ?? 0) > 1) {
                $fail('A line is on the bill twice.');

                return;
            }
        }
    }

    /** The dots must be exactly as many as the size says: printers take them as they are. */
    private static function logoFits(string $attribute, mixed $value, Closure $fail): void
    {
        $bits = is_array($value) && is_string($value['bits'] ?? null) ? base64_decode($value['bits'], true) : false;
        if ($bits === false || strlen($bits) !== intdiv((int) ($value['w'] ?? 0) + 7, 8) * (int) ($value['h'] ?? 0)) {
            $fail('This logo could not be read. Pick the picture again.');
        }
    }
}
