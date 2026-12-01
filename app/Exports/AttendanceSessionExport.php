<?php

namespace App\Exports;

use App\Models\AttendanceSession;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

class AttendanceSessionExport extends DefaultValueBinder implements FromQuery, WithCustomValueBinder, WithHeadings, WithMapping
{
    public function __construct(private AttendanceSession $session) {}

    public function query(): Builder
    {
        return Member::query()
            ->leftJoin('attendance_records', function ($join) {
                $join->on('attendance_records.member_id', '=', 'members.id')
                    ->where('attendance_records.attendance_session_id', '=', $this->session->id);
            })
            ->select([
                'members.record_number',
                'members.member_id',
                'members.name',
                'members.status',
                'members.room_number',
                'members.remarks',
                'attendance_records.attendance_status',
            ])
            ->orderBy('members.record_number')
            ->orderBy('members.id');
    }

    public function headings(): array
    {
        $sessionDateTime = $this->session->started_at
            ? $this->session->started_at->timezone(config('app.timezone'))->format('Y-m-d H:i:s T')
            : 'Not recorded';

        return [
            ['Session name', $this->session->name],
            ['Session date/time', $sessionDateTime],
            [],
            ['No. / Record Number', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks', 'Attendance'],
        ];
    }

    public function map($member): array
    {
        return [
            $member->record_number,
            (string) $member->member_id,
            $member->name,
            $member->status,
            $member->room_number,
            $member->remarks,
            match ($member->attendance_status) {
                'present' => 'Present',
                'absent' => 'Absent',
                default => 'Unmarked',
            },
        ];
    }

    public function bindValue(Cell $cell, mixed $value): bool
    {
        if ($cell->getColumn() === 'B' && $cell->getRow() >= 5) {
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }
}
