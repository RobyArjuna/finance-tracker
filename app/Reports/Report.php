<?php

namespace App\Reports;

final readonly class Report
{
    public function __construct(
        public string $type, // weekly | monthly
        public PeriodSummary $current,
        public PeriodSummary $previous,
    ) {}
}
