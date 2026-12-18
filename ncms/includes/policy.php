<?php
/**
 * Business rules from the system flowchart, kept free of database code so they can be unit-tested.
 *
 * Decision 1:  1st Minor offense                  -> automated warning
 *              Repeated / Intermediate / Major     -> flag account, notify, queue counseling or hearing
 * Decision 2:  compliant if completed on or before the END of the deadline day.
 */
final class OffensePolicy
{
    public const SEVERITIES = ['minor', 'intermediate', 'major'];
    public const ROUTE_WARNING  = 'warning';
    public const ROUTE_ESCALATE = 'escalate';

    /** @param int $priorOffenses earlier, non-dismissed incidents of the same student */
    public static function route(string $severity, int $priorOffenses): string
    {
        if (!in_array($severity, self::SEVERITIES, true)) {
            throw new InvalidArgumentException("Unknown severity: {$severity}");
        }
        if ($priorOffenses < 0) {
            throw new InvalidArgumentException('Prior offenses cannot be negative.');
        }
        return ($severity === 'minor' && $priorOffenses === 0) ? self::ROUTE_WARNING : self::ROUTE_ESCALATE;
    }

    /** Major offenses go to a disciplinary hearing; everything else to counseling. */
    public static function interventionType(string $severity): string
    {
        return $severity === 'major' ? 'hearing' : 'counseling';
    }

    public static function isOnTime(string $completedAt, string $deadlineDate): bool
    {
        return strtotime($completedAt) <= strtotime(substr($deadlineDate, 0, 10) . ' 23:59:59');
    }

    public static function ordinal(int $n): string
    {
        $mod100 = $n % 100;
        if ($mod100 >= 11 && $mod100 <= 13) {
            return $n . 'th';
        }
        $suffix = [1 => 'st', 2 => 'nd', 3 => 'rd'][$n % 10] ?? 'th';
        return $n . $suffix;
    }
}
