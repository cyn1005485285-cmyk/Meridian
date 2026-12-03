<?php

namespace Tests\Unit;

use App\Support\ExcelDate;
use App\Support\Normalize;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class NormalizeAndDateTest extends TestCase
{
    public function test_numbers(): void
    {
        $this->assertSame([null, true], Normalize::number('#N/A'));
        $this->assertSame([null, false], Normalize::number(''));
        $this->assertSame([2, false], Normalize::number('2'));
        $this->assertSame([62.2, false], Normalize::number(62.2));
        $this->assertSame('38001', Normalize::text(38001.0));
    }

    public function test_text_dates_with_note(): void
    {
        [$d, $note] = ExcelDate::parse('2026/11/29-replace');
        $this->assertSame('2026-11-29', $d->format('Y-m-d'));
        $this->assertSame('replace', $note);
        [$d2] = ExcelDate::parse(46356);
        $this->assertSame('2026-11-30', $d2->format('Y-m-d'));
        $this->assertSame([null, ''], ExcelDate::parse('明天'));
    }

    public function test_guess_date_from_filename(): void
    {
        $today = CarbonImmutable::create(2026, 12, 3);
        $this->assertSame('2026-12-01', ExcelDate::guessFromFilename('12.1可用库存.xlsx', $today)?->format('Y-m-d'));
        $this->assertSame('2025-12-30', ExcelDate::guessFromFilename('12.30可用库存.xlsx', $today)?->format('Y-m-d'));
        $this->assertNull(ExcelDate::guessFromFilename('可用库存.xlsx', $today));
    }
}
