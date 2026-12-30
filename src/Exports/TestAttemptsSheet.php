<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;

final class TestAttemptsSheet implements FromArray, WithHeadings, WithTitle
{
    /**
     * @param  list<array{first_name: string, last_name: string, email: string, course: string, test: string, attempt_number: int, submitted_at: string, score: string, required_score: string, result: string}>  $rows
     */
    public function __construct(
        private readonly array $rows,
        private readonly bool $singleName,
    ) {}

    public function title(): string
    {
        return 'Test attempts';
    }

    public function headings(): array
    {
        $nameHeadings = $this->singleName
            ? ['Name']
            : ['First Name', 'Last Name'];

        return array_merge($nameHeadings, [
            'Email',
            'Course',
            'Test',
            'Attempt',
            'Submitted At',
            'Score',
            'Required Score',
            'Result',
        ]);
    }

    public function array(): array
    {
        return array_map(function (array $row): array {
            $identity = $this->singleName
                ? [$row['first_name']]
                : [$row['first_name'], $row['last_name']];

            return array_merge($identity, [
                $row['email'],
                $row['course'],
                $row['test'],
                $row['attempt_number'],
                $row['submitted_at'],
                $row['score'],
                $row['required_score'],
                $row['result'],
            ]);
        }, $this->rows);
    }
}
