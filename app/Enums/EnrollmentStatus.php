<?php

namespace App\Enums;

enum EnrollmentStatus: string
{
    case ACTIVE = 'active';
    case PROMOTED = 'promoted';
    case REPEATED = 'repeated';
    case WITHDRAWN = 'withdrawn';
    case GRADUATED = 'graduated';

    public function label(): string
    {
        return match ($this) {
            self::ACTIVE => 'Active',
            self::PROMOTED => 'Promoted',
            self::REPEATED => 'Repeated',
            self::WITHDRAWN => 'Withdrawn',
            self::GRADUATED => 'Graduated',
        };
    }

    /**
     * Statuses representing students who participated in an academic session
     * and should appear in broadsheets, report cards, and class rankings.
     *
     * @return list<self>
     */
    public static function reportable(): array
    {
        return [
            self::ACTIVE,
            self::PROMOTED,
            self::REPEATED,
            self::GRADUATED,
        ];
    }
}
