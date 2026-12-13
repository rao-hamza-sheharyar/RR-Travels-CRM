<?php

namespace App\Services;

use ZipArchive;

class FinanceGrossProfitXlsxService
{
    // FINANCE_GROSS_PROFIT_XLSX_SERVICE_V1_20260911
    public function create(array $report): string
    {
        $path = rtrim(
            sys_get_temp_dir(),
            DIRECTORY_SEPARATOR
        )
            .DIRECTORY_SEPARATOR
            .'rr-gross-profit-'
            .bin2hex(random_bytes(8))
            .'.xlsx';

        $zip = new ZipArchive();

        $opened = $zip->open(
            $path,
            ZipArchive::CREATE
            | ZipArchive::OVERWRITE
        );

        if ($opened !== true) {
            throw new \RuntimeException(
                'Gross Profit Excel file could not be created.'
            );
        }

        try {
            $zip->addFromString(
                '[Content_Types].xml',
                $this->contentTypes()
            );

            $zip->addFromString(
                '_rels/.rels',
                $this->rootRelationships()
            );

            $zip->addFromString(
                'xl/workbook.xml',
                $this->workbook()
            );

            $zip->addFromString(
                'xl/_rels/workbook.xml.rels',
                $this->workbookRelationships()
            );

            $zip->addFromString(
                'xl/styles.xml',
                $this->styles()
            );

            $zip->addFromString(
                'xl/worksheets/sheet1.xml',
                $this->sheet($report)
            );

            if (! $zip->close()) {
                throw new \RuntimeException(
                    'Gross Profit Excel file could not be finalized.'
                );
            }
        } catch (\Throwable $exception) {
            @$zip->close();
            @unlink($path);

            throw $exception;
        }

        return $path;
    }

    private function sheet(array $report): string
    {
        $issued = array_values(
            $report['issued']
            ?? []
        );

        $cancelled = array_values(
            $report['cancelled']
            ?? []
        );

        $refundOnly = array_values(
            $report['refund_only'] ?? []
        );

        $summary =
            $report['summary']
            ?? [];

        $rows = [];

        $merges = [
            'A1:H1',
            'L1:M1',
            'B6:F6',
            'A7:M7',
        ];

        $rows[] = $this->row(
            1,
            [
                $this->stringCell(
                    'A1',
                    'Gross Profit Sheet',
                    1
                ),

                $this->stringCell(
                    'L1',
                    'RR Travels',
                    2
                ),
            ],
            24
        );

        $rows[] =
            $this->row(
                2,
                []
            );

        $rows[] = $this->row(
            3,
            [
                $this->stringCell(
                    'A3',
                    'From :',
                    3
                ),

                $this->stringCell(
                    'B3',
                    $this->displayDate(
                        (string) (
                            $report['from']
                            ?? ''
                        )
                    ),
                    0
                ),

                $this->stringCell(
                    'C3',
                    'To :',
                    3
                ),

                $this->stringCell(
                    'D3',
                    $this->displayDate(
                        (string) (
                            $report['to']
                            ?? ''
                        )
                    ),
                    0
                ),

                $this->stringCell(
                    'L3',
                    'Generated :',
                    3
                ),

                $this->stringCell(
                    'M3',
                    $this->displayDate(
                        (string) (
                            $report[
                                'generated_at'
                            ]
                            ?? ''
                        )
                    ),
                    0
                ),
            ]
        );

        $rows[] = $this->row(
            4,
            [
                $this->stringCell(
                    'A4',
                    'Agent :',
                    3
                ),

                $this->stringCell(
                    'B4',
                    (string) (
                        $report[
                            'agent_name'
                        ]
                        ?? ''
                    ),
                    0
                ),
            ]
        );

        $rows[] = $this->row(
            5,
            [
                $this->stringCell(
                    'A5',
                    'Brand :',
                    3
                ),

                $this->stringCell(
                    'B5',
                    (string) (
                        $report[
                            'brand'
                        ]
                        ?? 'RR Travels'
                    ),
                    0
                ),
            ]
        );

        $rows[] = $this->row(
            6,
            [
                $this->stringCell(
                    'A6',
                    'Supplier :',
                    3
                ),

                $this->stringCell(
                    'B6',
                    (string) (
                        $report[
                            'supplier'
                        ]
                        ?? 'Not recorded'
                    ),
                    0
                ),
            ]
        );

        $rows[] = $this->row(
            7,
            [
                $this->stringCell(
                    'A7',
                    'Issued Bookings',
                    4
                ),
            ],
            20
        );

        $rows[] = $this->row(
            8,
            $this->issuedHeaders(),
            32
        );

        $rowNumber = 9;

        $issuedPax = 0;
        $issuedSale = 0.0;
        $issuedSupplier = 0.0;
        $issuedAdditional = 0.0;
        $issuedTotalCost = 0.0;
        $issuedProfit = 0.0;

        if ($issued === []) {
            $merges[] =
                "A{$rowNumber}:M{$rowNumber}";

            $rows[] = $this->row(
                $rowNumber,
                [
                    $this->stringCell(
                        "A{$rowNumber}",
                        'No issued bookings for this selection.',
                        6
                    ),
                ]
            );

            $rowNumber++;
        } else {
            foreach (
                $issued
                as $index => $line
            ) {
                $pax =
                    (int) (
                        $line['pax']
                        ?? 0
                    );

                $sale =
                    (float) (
                        $line[
                            'sale_price'
                        ]
                        ?? 0
                    );

                $supplierCost =
                    (float) (
                        $line[
                            'supplier_cost'
                        ]
                        ?? 0
                    );

                $additionalCost =
                    (float) (
                        $line[
                            'additional_cost'
                        ]
                        ?? 0
                    );

                $totalCost =
                    round(
                        $supplierCost
                        + $additionalCost,
                        2
                    );

                $profit =
                    $line['profit'] === null
                        ? null
                        : (float) $line[
                            'profit'
                        ];

                $issuedPax +=
                    $pax;

                $issuedSale +=
                    $sale;

                $issuedSupplier +=
                    $supplierCost;

                $issuedAdditional +=
                    $additionalCost;

                $issuedTotalCost +=
                    $totalCost;

                if ($profit !== null) {
                    $issuedProfit +=
                        $profit;
                }

                $rows[] = $this->row(
                    $rowNumber,
                    [
                        $this->integerCell(
                            "A{$rowNumber}",
                            $index + 1,
                            11
                        ),

                        $this->stringCell(
                            "B{$rowNumber}",
                            $this->displayDate(
                                (string) (
                                    $line[
                                        'date'
                                    ]
                                    ?? ''
                                )
                            ),
                            6
                        ),

                        $this->stringCell(
                            "C{$rowNumber}",
                            (string) (
                                $line[
                                    'agent_name'
                                ]
                                ?? ''
                            ),
                            6
                        ),

                        $this->stringCell(
                            "D{$rowNumber}",
                            (string) (
                                $line[
                                    'booking_no'
                                ]
                                ?? ''
                            ),
                            6
                        ),

                        $this->stringCell(
                            "E{$rowNumber}",
                            (string) (
                                $line[
                                    'supplier_reference'
                                ]
                                ?? ''
                            ),
                            6
                        ),

                        $this->stringCell(
                            "F{$rowNumber}",
                            (string) (
                                $line[
                                    'customer_name'
                                ]
                                ?? ''
                            ),
                            6
                        ),

                        $this->stringCell(
                            "G{$rowNumber}",
                            (string) (
                                $line[
                                    'destination'
                                ]
                                ?? ''
                            ),
                            6
                        ),

                        $this->integerCell(
                            "H{$rowNumber}",
                            $pax,
                            11
                        ),

                        $this->numberCell(
                            "I{$rowNumber}",
                            $sale,
                            7
                        ),

                        $this->numberCell(
                            "J{$rowNumber}",
                            $supplierCost,
                            7
                        ),

                        $this->numberCell(
                            "K{$rowNumber}",
                            $additionalCost,
                            7
                        ),

                        $this->numberCell(
                            "L{$rowNumber}",
                            $totalCost,
                            7
                        ),

                        $profit === null
                            ? $this->stringCell(
                                "M{$rowNumber}",
                                'REVIEW',
                                10
                            )
                            : $this->numberCell(
                                "M{$rowNumber}",
                                $profit,
                                7
                            ),
                    ]
                );

                $rowNumber++;
            }
        }

        $rows[] = $this->row(
            $rowNumber,
            [
                $this->stringCell(
                    "G{$rowNumber}",
                    'Total',
                    8
                ),

                $this->integerCell(
                    "H{$rowNumber}",
                    $issuedPax,
                    8
                ),

                $this->numberCell(
                    "I{$rowNumber}",
                    $issuedSale,
                    9
                ),

                $this->numberCell(
                    "J{$rowNumber}",
                    $issuedSupplier,
                    9
                ),

                $this->numberCell(
                    "K{$rowNumber}",
                    $issuedAdditional,
                    9
                ),

                $this->numberCell(
                    "L{$rowNumber}",
                    $issuedTotalCost,
                    9
                ),

                $this->numberCell(
                    "M{$rowNumber}",
                    $issuedProfit,
                    9
                ),
            ]
        );

        $rowNumber += 2;

        // Separate refund-only performance adjustments.
        // These are not booking cancellations.
        if ($refundOnly !== []) {
            $merges[] = "A{$rowNumber}:M{$rowNumber}";

            $rows[] = $this->row(
                $rowNumber,
                [
                    $this->stringCell(
                        "A{$rowNumber}",
                        'Refund Adjustments',
                        4
                    ),
                ],
                22
            );

            $rowNumber++;

            $rows[] = $this->row(
                $rowNumber,
                [
                    $this->stringCell("A{$rowNumber}", 'Booking', 4),
                    $this->stringCell("B{$rowNumber}", 'Date', 4),
                    $this->stringCell("C{$rowNumber}", 'Agent', 4),
                    $this->stringCell("D{$rowNumber}", 'Received', 4),
                    $this->stringCell("E{$rowNumber}", 'Refunded', 4),
                    $this->stringCell("F{$rowNumber}", 'Supplier cost', 4),
                    $this->stringCell("G{$rowNumber}", 'Other costs', 4),
                    $this->stringCell("H{$rowNumber}", 'Gross profit', 4),
                ],
                28
            );

            $rowNumber++;

            $refundAdjustmentProfit = 0.0;

            foreach ($refundOnly as $refundLine) {
                $profit = round(
                    (float) ($refundLine['profit'] ?? 0),
                    2
                );

                $refundAdjustmentProfit += $profit;

                $rows[] = $this->row(
                    $rowNumber,
                    [
                        $this->stringCell(
                            "A{$rowNumber}",
                            (string) ($refundLine['booking_no'] ?? ''),
                            6
                        ),
                        $this->stringCell(
                            "B{$rowNumber}",
                            (string) ($refundLine['date'] ?? ''),
                            6
                        ),
                        $this->stringCell(
                            "C{$rowNumber}",
                            (string) ($refundLine['agent_name'] ?? ''),
                            6
                        ),
                        $this->numberCell(
                            "D{$rowNumber}",
                            (float) ($refundLine['amount_received'] ?? 0),
                            9
                        ),
                        $this->numberCell(
                            "E{$rowNumber}",
                            (float) ($refundLine['amount_refunded'] ?? 0),
                            9
                        ),
                        $this->numberCell(
                            "F{$rowNumber}",
                            (float) ($refundLine['supplier_cost'] ?? 0),
                            9
                        ),
                        $this->numberCell(
                            "G{$rowNumber}",
                            (float) ($refundLine['additional_cost'] ?? 0),
                            9
                        ),
                        $this->numberCell(
                            "H{$rowNumber}",
                            $profit,
                            9
                        ),
                    ],
                    22
                );

                $rowNumber++;
            }

            $rows[] = $this->row(
                $rowNumber,
                [
                    $this->stringCell(
                        "A{$rowNumber}",
                        'Refund adjustment subtotal',
                        4
                    ),
                    $this->numberCell(
                        "H{$rowNumber}",
                        round($refundAdjustmentProfit, 2),
                        9
                    ),
                ],
                22
            );

            $rowNumber++;

            $merges[] = "A{$rowNumber}:L{$rowNumber}";

            $rows[] = $this->row(
                $rowNumber,
                [
                    $this->stringCell(
                        "A{$rowNumber}",
                        'Combined gross profit including refund adjustments',
                        4
                    ),
                    $this->numberCell(
                        "M{$rowNumber}",
                        round(
                            (float) ($summary['total_gross_profit'] ?? 0),
                            2
                        ),
                        9
                    ),
                ],
                24
            );

            $rowNumber += 2;
        }


        $merges[] =
            "A{$rowNumber}:M{$rowNumber}";

        $rows[] = $this->row(
            $rowNumber,
            [
                $this->stringCell(
                    "A{$rowNumber}",
                    'Cancelled Bookings',
                    4
                ),
            ],
            20
        );

        $rowNumber++;

        $rows[] = $this->row(
            $rowNumber,
            $this->cancelledHeaders(
                $rowNumber
            ),
            32
        );

        $rowNumber++;

        $cancelledPax = 0;
        $cancelledReceived = 0.0;
        $cancelledRefunded = 0.0;
        $cancelledSupplier = 0.0;
        $cancelledAdditional = 0.0;
        $cancelledProfit = 0.0;

        if ($cancelled === []) {
            $merges[] =
                "A{$rowNumber}:M{$rowNumber}";

            $rows[] = $this->row(
                $rowNumber,
                [
                    $this->stringCell(
                        "A{$rowNumber}",
                        'No cancelled bookings for this selection.',
                        6
                    ),
                ]
            );

            $rowNumber++;
        } else {
            foreach (
                $cancelled
                as $index => $line
            ) {
                $pax =
                    (int) (
                        $line['pax']
                        ?? 0
                    );

                $received =
                    (float) (
                        $line[
                            'amount_received'
                        ]
                        ?? 0
                    );

                $refunded =
                    (float) (
                        $line[
                            'amount_refunded'
                        ]
                        ?? 0
                    );

                $supplierCost =
                    (float) (
                        $line[
                            'supplier_cost'
                        ]
                        ?? 0
                    );

                $additionalCost =
                    (float) (
                        $line[
                            'additional_cost'
                        ]
                        ?? 0
                    );

                $profit =
                    (float) (
                        $line['profit']
                        ?? 0
                    );

                $cancelledPax +=
                    $pax;

                $cancelledReceived +=
                    $received;

                $cancelledRefunded +=
                    $refunded;

                $cancelledSupplier +=
                    $supplierCost;

                $cancelledAdditional +=
                    $additionalCost;

                $cancelledProfit +=
                    $profit;

                $rows[] = $this->row(
                    $rowNumber,
                    [
                        $this->integerCell(
                            "A{$rowNumber}",
                            $index + 1,
                            11
                        ),

                        $this->stringCell(
                            "B{$rowNumber}",
                            $this->displayDate(
                                (string) (
                                    $line[
                                        'date'
                                    ]
                                    ?? ''
                                )
                            ),
                            6
                        ),

                        $this->stringCell(
                            "C{$rowNumber}",
                            (string) (
                                $line[
                                    'agent_name'
                                ]
                                ?? ''
                            ),
                            6
                        ),

                        $this->stringCell(
                            "D{$rowNumber}",
                            (string) (
                                $line[
                                    'booking_no'
                                ]
                                ?? ''
                            ),
                            6
                        ),

                        $this->stringCell(
                            "E{$rowNumber}",
                            (string) (
                                $line[
                                    'supplier_reference'
                                ]
                                ?? ''
                            ),
                            6
                        ),

                        $this->stringCell(
                            "F{$rowNumber}",
                            (string) (
                                $line[
                                    'customer_name'
                                ]
                                ?? ''
                            ),
                            6
                        ),

                        $this->stringCell(
                            "G{$rowNumber}",
                            (string) (
                                $line[
                                    'destination'
                                ]
                                ?? ''
                            ),
                            6
                        ),

                        $this->integerCell(
                            "H{$rowNumber}",
                            $pax,
                            11
                        ),

                        $this->numberCell(
                            "I{$rowNumber}",
                            $received,
                            7
                        ),

                        $this->numberCell(
                            "J{$rowNumber}",
                            $refunded,
                            7
                        ),

                        $this->numberCell(
                            "K{$rowNumber}",
                            $supplierCost,
                            7
                        ),

                        $this->numberCell(
                            "L{$rowNumber}",
                            $additionalCost,
                            7
                        ),

                        $this->numberCell(
                            "M{$rowNumber}",
                            $profit,
                            7
                        ),
                    ]
                );

                $rowNumber++;
            }
        }

        $rows[] = $this->row(
            $rowNumber,
            [
                $this->stringCell(
                    "G{$rowNumber}",
                    'Total',
                    8
                ),

                $this->integerCell(
                    "H{$rowNumber}",
                    $cancelledPax,
                    8
                ),

                $this->numberCell(
                    "I{$rowNumber}",
                    $cancelledReceived,
                    9
                ),

                $this->numberCell(
                    "J{$rowNumber}",
                    $cancelledRefunded,
                    9
                ),

                $this->numberCell(
                    "K{$rowNumber}",
                    $cancelledSupplier,
                    9
                ),

                $this->numberCell(
                    "L{$rowNumber}",
                    $cancelledAdditional,
                    9
                ),

                $this->numberCell(
                    "M{$rowNumber}",
                    $cancelledProfit,
                    9
                ),
            ]
        );

        $rowNumber += 2;

        $merges[] =
            "I{$rowNumber}:K{$rowNumber}";

        $merges[] =
            "L{$rowNumber}:M{$rowNumber}";

        $rows[] = $this->row(
            $rowNumber,
            [
                $this->stringCell(
                    "I{$rowNumber}",
                    'Total Gross Profit GBP',
                    8
                ),

                $this->numberCell(
                    "L{$rowNumber}",
                    (float) (
                        $summary[
                            'total_gross_profit'
                        ]
                        ?? 0
                    ),
                    9
                ),
            ],
            22
        );

        $rowNumber++;

        $warnings = [];

        if (
            ! empty(
                $summary[
                    'missing_cost_booking_refs'
                ]
            )
        ) {
            $warnings[] =
                'Missing issued-booking cost: '
                .implode(
                    ', ',
                    $summary[
                        'missing_cost_booking_refs'
                    ]
                )
                .'. Profit for these bookings is excluded from Total Gross Profit.';
        }

        if (
            (int) (
                $summary[
                    'historical_fallback_count'
                ]
                ?? 0
            ) > 0
        ) {
            $warnings[] =
                (int) $summary[
                    'historical_fallback_count'
                ]
                .' historical row(s) use Booking Date because no Issue/Cancel workflow event exists.';
        }

        foreach (
            $warnings
            as $warning
        ) {
            $merges[] =
                "A{$rowNumber}:M{$rowNumber}";

            $rows[] = $this->row(
                $rowNumber,
                [
                    $this->stringCell(
                        "A{$rowNumber}",
                        $warning,
                        10
                    ),
                ],
                30
            );

            $rowNumber++;
        }

        $lastRow =
            max(
                1,
                $rowNumber - 1
            );

        $sheetData =
            implode(
                '',
                $rows
            );

        $mergeXml =
            implode(
                '',
                array_map(
                    fn (
                        string $merge
                    ): string =>
                        '<mergeCell ref="'
                        .$merge
                        .'"/>',
                    $merges
                )
            );

        return
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<dimension ref="A1:M'
            .$lastRow
            .'"/>'
            .'<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            .'<sheetViews><sheetView workbookViewId="0">'
            .'<pane ySplit="8" topLeftCell="A9" activePane="bottomLeft" state="frozen"/>'
            .'</sheetView></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="18"/>'
            .'<cols>'
            .'<col min="1" max="1" width="7" customWidth="1"/>'
            .'<col min="2" max="2" width="13" customWidth="1"/>'
            .'<col min="3" max="3" width="15" customWidth="1"/>'
            .'<col min="4" max="4" width="16" customWidth="1"/>'
            .'<col min="5" max="5" width="19" customWidth="1"/>'
            .'<col min="6" max="6" width="31" customWidth="1"/>'
            .'<col min="7" max="7" width="12" customWidth="1"/>'
            .'<col min="8" max="8" width="7" customWidth="1"/>'
            .'<col min="9" max="13" width="15" customWidth="1"/>'
            .'</cols>'
            .'<sheetData>'
            .$sheetData
            .'</sheetData>'
            .'<mergeCells count="'
            .count($merges)
            .'">'
            .$mergeXml
            .'</mergeCells>'
            .'<pageMargins left="0.25" right="0.25" top="0.35" bottom="0.35" header="0.2" footer="0.2"/>'
            .'<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
            .'</worksheet>';
    }

    private function issuedHeaders(): array
    {
        return $this->headerCells(
            8,
            [
                'Sr. No.',
                'Issue Date',
                'Agent Name',
                'Booking Ref No.',
                'Supplier Ref No.',
                'Customer Name',
                'Dest.',
                'Pax',
                'Sale Price',
                'Supplier Cost',
                'Additional Cost',
                'Total Cost',
                'Profit',
            ]
        );
    }

    private function cancelledHeaders(
        int $row
    ): array {
        return $this->headerCells(
            $row,
            [
                'Sr. No.',
                'Cancel Date',
                'Agent Name',
                'Booking Ref No.',
                'Supplier Ref No.',
                'Customer Name',
                'Dest.',
                'Pax',
                'Amount Received',
                'Amount Refunded',
                'Supplier Cost',
                'Additional Exp.',
                'Profit',
            ]
        );
    }

    private function headerCells(
        int $row,
        array $labels
    ): array {
        $cells = [];

        foreach (
            $labels
            as $index => $label
        ) {
            $cells[] =
                $this->stringCell(
                    $this->column(
                        $index + 1
                    )
                    .$row,
                    $label,
                    5
                );
        }

        return $cells;
    }

    private function row(
        int $number,
        array $cells,
        ?float $height = null
    ): string {
        $attributes =
            ' r="'.$number.'"';

        if ($height !== null) {
            $attributes .=
                ' ht="'.$height
                .'" customHeight="1"';
        }

        return
            '<row'
            .$attributes
            .'>'
            .implode('', $cells)
            .'</row>';
    }

    private function stringCell(
        string $reference,
        string $value,
        int $style
    ): string {
        return
            '<c r="'
            .$reference
            .'" s="'
            .$style
            .'" t="inlineStr"><is><t xml:space="preserve">'
            .$this->xml($value)
            .'</t></is></c>';
    }

    private function numberCell(
        string $reference,
        float $value,
        int $style
    ): string {
        return
            '<c r="'
            .$reference
            .'" s="'
            .$style
            .'" t="n"><v>'
            .number_format(
                $value,
                2,
                '.',
                ''
            )
            .'</v></c>';
    }

    private function integerCell(
        string $reference,
        int $value,
        int $style
    ): string {
        return
            '<c r="'
            .$reference
            .'" s="'
            .$style
            .'" t="n"><v>'
            .$value
            .'</v></c>';
    }

    private function displayDate(
        string $date
    ): string {
        $date =
            trim($date);

        if ($date === '') {
            return '';
        }

        $value =
            \DateTimeImmutable::createFromFormat(
                '!Y-m-d',
                substr(
                    $date,
                    0,
                    10
                )
            );

        return $value
            ? $value->format(
                'd-M-y'
            )
            : $date;
    }

    private function contentTypes(): string
    {
        return
            '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'</Types>';
    }

    private function rootRelationships(): string
    {
        return
            '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    private function workbook(): string
    {
        return
            '<?xml version="1.0" encoding="UTF-8"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets>'
            .'<sheet name="Gross Profit Sheet" sheetId="1" r:id="rId1"/>'
            .'</sheets>'
            .'<calcPr calcId="191029" fullCalcOnLoad="1" forceFullCalc="1"/>'
            .'</workbook>';
    }

    private function workbookRelationships(): string
    {
        return
            '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>';
    }

    private function styles(): string
    {
        return
            '<?xml version="1.0" encoding="UTF-8"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts>'
            .'<fonts count="4">'
            .'<font><sz val="11"/><name val="Calibri"/><family val="2"/></font>'
            .'<font><b/><sz val="11"/><name val="Calibri"/><family val="2"/></font>'
            .'<font><b/><sz val="16"/><name val="Calibri"/><family val="2"/></font>'
            .'<font><b/><color rgb="FFFFFFFF"/><sz val="11"/><name val="Calibri"/><family val="2"/></font>'
            .'</fonts>'
            .'<fills count="5">'
            .'<fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FF129DD1"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFE7E6E6"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFFFF2CC"/><bgColor indexed="64"/></patternFill></fill>'
            .'</fills>'
            .'<borders count="2">'
            .'<border/>'
            .'<border>'
            .'<left style="thin"><color rgb="FFB7B7B7"/></left>'
            .'<right style="thin"><color rgb="FFB7B7B7"/></right>'
            .'<top style="thin"><color rgb="FFB7B7B7"/></top>'
            .'<bottom style="thin"><color rgb="FFB7B7B7"/></bottom>'
            .'<diagonal/>'
            .'</border>'
            .'</borders>'
            .'<cellStyleXfs count="1">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>'
            .'</cellStyleXfs>'
            .'<cellXfs count="12">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"><alignment horizontal="right"/></xf>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'<xf numFmtId="0" fontId="3" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            .'<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="1" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
            .'<xf numFmtId="164" fontId="1" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right"/></xf>'
            .'<xf numFmtId="0" fontId="1" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment wrapText="1"/></xf>'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            .'</cellXfs>'
            .'</styleSheet>';
    }

    private function column(
        int $number
    ): string {
        $column = '';

        while ($number > 0) {
            $number--;

            $column =
                chr(
                    65
                    + (
                        $number % 26
                    )
                )
                .$column;

            $number =
                intdiv(
                    $number,
                    26
                );
        }

        return $column;
    }

    private function xml(
        string $value
    ): string {
        return htmlspecialchars(
            $value,
            ENT_QUOTES
            | ENT_XML1,
            'UTF-8'
        );
    }
}
