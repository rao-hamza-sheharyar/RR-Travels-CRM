<?php

namespace App\Services;

use ZipArchive;

class AttendanceXlsxExportService
{
    public function create(
        array $report
    ): string {
        $directory =
            storage_path(
                'app/attendance-exports'
            );

        if (! is_dir($directory)) {
            mkdir(
                $directory,
                0755,
                true
            );
        }

        $path =
            $directory
            .'/attendance-'
            .bin2hex(
                random_bytes(8)
            )
            .'.xlsx';

        $zip =
            new ZipArchive();

        $opened =
            $zip->open(
                $path,
                ZipArchive::CREATE
                | ZipArchive::OVERWRITE
            );

        if ($opened !== true) {
            throw new \RuntimeException(
                'Excel file could not be created.'
            );
        }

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
            $this->sheet(
                $report
            )
        );

        $zip->close();

        return $path;
    }

    private function sheet(
        array $report
    ): string {
        $employee =
            $report['employee'];

        $policy =
            $report['policy'];

        $summary =
            $report['summary'];

        $rows = [
            [
                'RR Travels Monthly Attendance Report',
            ],

            [
                'Employee',
                $employee['name'],
                'Employee ID',
                $employee[
                    'employee_code'
                ],
            ],

            [
                'Email',
                $employee['email'],
                'Role',
                $employee['role'],
            ],

            [
                'Month',
                $summary['month'],
                'Timezone',
                $policy['timezone'],
            ],

            [
                'Shift',
                $policy['shift_start']
                .' - '
                .$policy['shift_end'],
                'Grace Period',
                $policy[
                    'grace_minutes'
                ].' minutes',
            ],

            [],

            [
                'MONTHLY SUMMARY',
            ],

            [
                'Working Days',
                $summary[
                    'completed_working_days'
                ],
                'Present',
                $summary[
                    'present_days'
                ],
                'Absent',
                $summary[
                    'absent_days'
                ],
            ],

            [
                'Approved Leaves',
                $summary[
                    'approved_leaves'
                ],
                'Half Days',
                $summary[
                    'half_days'
                ],
                'Late Arrivals',
                $summary[
                    'late_arrivals'
                ],
            ],

            [
                'On Time',
                $summary[
                    'on_time_days'
                ],
                'Early Logouts',
                $summary[
                    'early_departures'
                ],
                'Attendance %',
                $summary[
                    'attendance_percentage'
                ].'%',
            ],

            [
                'Total Late',
                $summary[
                    'total_late_display'
                ],
                'Completed Working Time',
                $summary[
                    'total_worked_display'
                ],
                'Average Arrival',
                $summary[
                    'average_arrival_time'
                ] ?? '—',
            ],

            [],

            [
                'Date',
                'Day',
                'Status',
                'Shift Start',
                'Arrival',
                'Late By',
                'Logout Time',
                'Logout Source',
                'Early Leave',
                'Working Time',
                'Verification Method',
                'Leave Note',
            ],
        ];

        foreach (
            $report['rows']
            as $record
        ) {
            $rows[] = [
                $record['date'],
                $record['day'],
                $record['status'],
                $record[
                    'scheduled_start'
                ],
                $record[
                    'check_in_time'
                ] ?? '—',
                $record[
                    'late_minutes'
                ].' min',
                $record[
                    'check_out_time'
                ] ?? '—',
                (
                    $record[
                        'check_out_source'
                    ] ?? null
                ) === 'logout'
                    ? 'Explicit Logout'
                    : (
                        (
                            $record[
                                'check_in_time'
                            ] ?? null
                        )
                            ? 'No Logout'
                            : '—'
                    ),
                (
                    $record[
                        'check_out_time'
                    ] ?? null
                )
                    ? (
                        $record[
                            'early_leave_minutes'
                        ].' min'
                    )
                    : '—',
                $record[
                    'worked_display'
                ],
                $record[
                    'verification_method'
                ] ?? '—',
                $record[
                    'leave_note'
                ] ?? '',
            ];
        }

        $sheetData = '';

        foreach (
            $rows
            as $rowIndex => $row
        ) {
            $number =
                $rowIndex + 1;

            $sheetData .=
                '<row r="'
                .$number
                .'">';

            foreach (
                $row
                as $columnIndex => $value
            ) {
                $column =
                    $this->column(
                        $columnIndex + 1
                    );

                $style =
                    $number === 1
                        ? 2
                        : (
                            in_array(
                                $number,
                                [7, 13],
                                true
                            )
                                ? 1
                                : 0
                        );

                $sheetData .=
                    '<c r="'
                    .$column
                    .$number
                    .'" t="inlineStr" s="'
                    .$style
                    .'"><is><t xml:space="preserve">'
                    .$this->xml(
                        (string) $value
                    )
                    .'</t></is></c>';
            }

            $sheetData .=
                '</row>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<cols>'
            .'<col min="1" max="1" width="14" customWidth="1"/>'
            .'<col min="2" max="3" width="18" customWidth="1"/>'
            .'<col min="4" max="12" width="21" customWidth="1"/>'
            .'</cols>'
            .'<sheetData>'
            .$sheetData
            .'</sheetData>'
            .'</worksheet>';
    }

    private function contentTypes(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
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
        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    private function workbook(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets>'
            .'<sheet name="Monthly Attendance" sheetId="1" r:id="rId1"/>'
            .'</sheets>'
            .'</workbook>';
    }

    private function workbookRelationships(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>';
    }

    private function styles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="3">'
            .'<font><sz val="11"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="16"/><name val="Calibri"/></font>'
            .'</fonts>'
            .'<fills count="2">'
            .'<fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill>'
            .'</fills>'
            .'<borders count="1"><border/></borders>'
            .'<cellStyleXfs count="1"><xf/></cellStyleXfs>'
            .'<cellXfs count="3">'
            .'<xf fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf fontId="1" fillId="0" borderId="0" xfId="0"/>'
            .'<xf fontId="2" fillId="0" borderId="0" xfId="0"/>'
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
