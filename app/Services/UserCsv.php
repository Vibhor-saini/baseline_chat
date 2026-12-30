<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Reads a file of people to add. A file can hold anything, so nothing is saved
 * here: every line comes back either ready or with the reason it can't be used.
 */
class UserCsv
{
    public const MAX_PEOPLE = 200;

    /** "tl", "TL-2", "team lead 3" */
    private const TL = '/^(?:tl|team lead|team leader)[ -]*([123])?$/';

    /** Column names people really use, for the ones we need. */
    private const COLUMNS = [
        'name'  => ['name', 'full name', 'user name', 'username', 'employee name', 'display name'],
        'first' => ['first name', 'firstname', 'given name'],
        'last'  => ['last name', 'lastname', 'surname', 'family name'],
        'email' => ['email', 'e mail', 'email address', 'e mail address', 'email id', 'mail'],
        'role'  => ['role', 'user role', 'access'],
        'job_title'  => ['job title', 'job', 'post', 'designation', 'position', 'title'],
        'department' => ['department', 'dept', 'department name'],
    ];

    /**
     * @return array{error: ?string, ignored: list<string>, rows: list<array{line: int, name: string, email: string, is_admin: bool, is_tl: bool, tl_level: int, job_title: ?string, department: ?string, problem: ?string}>}
     */
    public static function read(string $contents): array
    {
        $text = self::toUtf8($contents);
        if ($text === null) {
            return self::failed('This is not a CSV file. In Excel or Google Sheets, save the sheet as CSV and choose that file.');
        }

        $lines = self::lines($text);
        // The first line that isn't empty holds the column names
        $headerLine = array_key_first($lines);
        if ($headerLine === null) return self::failed('This file is empty.');

        [$columns, $ignored] = self::columns($lines[$headerLine]);
        unset($lines[$headerLine]);

        $hasName = isset($columns['name']) || isset($columns['first']);
        if (! $hasName || ! isset($columns['email'])) {
            $missing = $hasName ? '"email" is' : (isset($columns['email']) ? '"name" is' : '"name" and "email" are');
            return self::failed("The first line must hold the column names, and {$missing} missing. Download the sample file to see how it should look.");
        }
        if (! $lines) return self::failed('The file has column names but no people under them.');
        if (count($lines) > self::MAX_PEOPLE) {
            return self::failed('The file has ' . count($lines) . ' people. Please split it into files of ' . self::MAX_PEOPLE . ' or fewer.');
        }

        $rows  = [];
        $known = User::departments();
        foreach ($lines as $number => $cells) {
            $cell = fn (string $column) => isset($columns[$column]) ? Str::squish($cells[$columns[$column]] ?? '') : '';
            $role = Str::lower($cell('role'));
            $isTl = (bool) preg_match(self::TL, $role, $tl);

            $row = [
                'line'     => $number,
                'name'     => $cell('name') ?: trim($cell('first') . ' ' . $cell('last')),
                'email'    => Str::lower($cell('email')),
                'is_admin' => in_array($role, ['admin', 'administrator'], true),
                'is_tl'    => $isTl,
                'tl_level' => (int) ($tl[1] ?? 1),
            ] + User::tidyWork($cell('job_title'), $cell('department'), $known);
            if ($row['department']) $known[] = $row['department'];
            $row['problem'] = self::problem($row, $role);
            $rows[] = $row;
        }

        return ['error' => null, 'ignored' => $ignored, 'rows' => self::markDuplicates($rows)];
    }

    /** Easy to read out and type: no letters or digits that look alike. */
    public static function password(): string
    {
        $letters = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
        do {
            $password = '';
            for ($i = 0; $i < 12; $i++) $password .= $letters[random_int(0, strlen($letters) - 1)];
        } while (! preg_match('/[a-z]/', $password) || ! preg_match('/[A-Z]/', $password) || ! preg_match('/\d/', $password));

        return $password;
    }

    /** @param iterable<list<string>> $rows */
    public static function write(iterable $rows): string
    {
        $file = fopen('php://temp', 'r+');
        fwrite($file, "\u{FEFF}"); // so Excel reads names in any language
        foreach ($rows as $row) {
            // A cell starting like this would run as a formula in Excel
            fputcsv($file, array_map(fn ($cell) => preg_match('/^[=+\-@\t\r]/', $cell) ? "'" . $cell : $cell, $row), escape: '');
        }
        rewind($file);

        return stream_get_contents($file);
    }

    private static function failed(string $error): array
    {
        return ['error' => $error, 'ignored' => [], 'rows' => []];
    }

    /** Null when it isn't text at all, such as an .xlsx file or a photo with a .csv name. */
    private static function toUtf8(string $contents): ?string
    {
        if (str_starts_with($contents, "\xFF\xFE")) $contents = mb_convert_encoding(substr($contents, 2), 'UTF-8', 'UTF-16LE');
        elseif (str_starts_with($contents, "\xFE\xFF")) $contents = mb_convert_encoding(substr($contents, 2), 'UTF-8', 'UTF-16BE');
        elseif (str_starts_with($contents, "\xEF\xBB\xBF")) $contents = substr($contents, 3);

        if (preg_match('/[\x00-\x08\x0E-\x1F]/', $contents)) return null;

        // Older Excel versions save in this one
        return mb_check_encoding($contents, 'UTF-8') ? $contents : mb_convert_encoding($contents, 'UTF-8', 'Windows-1252');
    }

    /** @return array<int, list<string>> the lines that aren't empty, by line number */
    private static function lines(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $first = strtok(ltrim($text), "\n") ?: '';

        // Excel uses ; in some countries
        $counts = array_map(fn ($mark) => substr_count($first, $mark), [',' => ',', ';' => ';', "\t" => "\t"]);
        $separator = (string) array_search(max($counts), $counts, true);

        $file = fopen('php://temp', 'r+');
        fwrite($file, $text);
        rewind($file);

        $lines = [];
        for ($number = 1; ($cells = fgetcsv($file, null, $separator, escape: '')) !== false; $number++) {
            $cells = array_map(fn ($cell) => (string) $cell, $cells);
            if (trim(implode('', $cells)) !== '') $lines[$number] = $cells;
        }

        return $lines;
    }

    /** @return array{0: array<string, int>, 1: list<string>} where each column is, and the ones not used */
    private static function columns(array $header): array
    {
        $columns = $ignored = [];
        foreach ($header as $index => $title) {
            $plain = Str::of($title)->lower()->replace(['_', '-', '.'], ' ')->squish()->toString();
            foreach (self::COLUMNS as $column => $titles) {
                if (in_array($plain, $titles, true) && ! isset($columns[$column])) {
                    $columns[$column] = $index;
                    continue 2;
                }
            }
            if ($plain !== '') $ignored[] = Str::limit(Str::squish($title), 40);
        }

        return [$columns, $ignored];
    }

    private static function problem(array $row, string $role): ?string
    {
        if (str_ends_with($row['email'], '@example.com')) return 'This is the example from the sample file';
        if (! $row['is_tl'] && ! in_array($role, ['', 'admin', 'administrator', 'member', 'user'], true)) return 'Role must be admin, tl-1, tl-2, tl-3 or member';

        // The same rules as the "Add user" page
        return Validator::make($row, [
            'name'  => ['required', 'min:3', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'job_title'  => ['nullable', 'max:60'],
            'department' => ['nullable', 'max:60'],
        ], [
            'job_title.max'  => 'Job title is longer than 60 characters',
            'department.max' => 'Department is longer than 60 characters',
            'name.required'  => 'Name is missing',
            'name.min'       => 'Name must be at least 3 letters',
            'name.max'       => 'Name is too long',
            'email.required' => 'Email is missing',
            'email.email'    => 'Email is not valid',
            'email.max'      => 'Email is too long',
        ])->errors()->first() ?: null;
    }

    private static function markDuplicates(array $rows): array
    {
        $taken = User::whereIn(DB::raw('lower(email)'), array_column($rows, 'email'))
            ->pluck('email')->mapWithKeys(fn ($email) => [Str::lower($email) => true]);

        $seen = [];
        foreach ($rows as &$row) {
            if ($row['problem']) continue;
            if (isset($taken[$row['email']])) $row['problem'] = 'Already a user';
            elseif (isset($seen[$row['email']])) $row['problem'] = 'Same email as line ' . $seen[$row['email']];
            else $seen[$row['email']] = $row['line'];
        }

        return $rows;
    }
}
