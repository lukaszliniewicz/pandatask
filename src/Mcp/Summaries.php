<?php

namespace Pandatask\Mcp;

/** Small, deterministic summaries shared by the native workflow tools. */
final class Summaries {

    public static function collection( mixed $value, string $key ): array {
        $payload = self::record( $value );
        $items   = isset( $payload[ $key ] ) && is_array( $payload[ $key ] )
            ? $payload[ $key ]
            : ( is_array( $value ) && array_is_list( $value ) ? $value : array() );

        return array_values(
            array_filter(
                $items,
                static fn( $item ) => is_array( $item ) && ! array_is_list( $item )
            )
        );
    }

    public static function numberIds( mixed $value ): array {
        if ( is_string( $value ) && '' !== trim( $value ) ) {
            $value = explode( ',', $value );
        }
        if ( ! is_array( $value ) ) {
            return array();
        }

        $ids = array();
        foreach ( $value as $item ) {
            if ( is_array( $item ) || is_object( $item ) || null === $item || '' === $item ) {
                continue;
            }
            $number = (float) $item;
            if ( is_finite( $number ) && $number > 0 && floor( $number ) === $number ) {
                $ids[] = (int) $number;
            }
        }

        return $ids;
    }

    public static function todayIso( ?\DateTimeImmutable $now = null ): string {
        return ( $now ?? new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d' );
    }

    public static function summarizeTasks( array $tasks, string $today ): array {
        $recurring = 0;
        $open      = array();
        foreach ( $tasks as $task ) {
            if ( self::enabled( $task['is_recurring'] ?? null ) ) {
                ++$recurring;
            }
            if ( 'done' !== ( $task['status'] ?? null ) ) {
                $open[] = $task;
            }
        }

        $overdue       = array();
        $due_today     = array();
        $due_next_week = array();
        $high_priority  = array();
        $unassigned     = array();
        $blocked        = array();
        $horizon        = self::addDays( $today, 7 );

        foreach ( $open as $task ) {
            $deadline = self::dateValue( $task['deadline'] ?? null );
            if ( null !== $deadline && $deadline < $today ) {
                $overdue[] = $task;
            }
            if ( $today === $deadline ) {
                $due_today[] = $task;
            }
            if ( null !== $deadline && $deadline > $today && $deadline <= $horizon ) {
                $due_next_week[] = $task;
            }
            if ( (float) ( $task['priority'] ?? 0 ) >= 8 ) {
                $high_priority[] = $task;
            }
            if ( 0 === count( self::numberIds( $task['assigned_user_ids'] ?? null ) ) ) {
                $unassigned[] = $task;
            }
            if ( self::enabled( $task['is_blocked'] ?? null ) ) {
                $blocked[] = $task;
            }
        }

        $by_status = array(
            'pending'     => self::countStatus( $tasks, 'pending' ),
            'in_progress' => self::countStatus( $tasks, 'in-progress' ),
            'done'        => self::countStatus( $tasks, 'done' ),
        );

        return array(
            'total'            => count( $tasks ),
            'total_records'    => count( $tasks ),
            'by_status'        => $by_status,
            'overdue'          => count( $overdue ),
            'due_today'        => count( $due_today ),
            'due_next_7_days'  => count( $due_next_week ),
            'high_priority_open' => count( $high_priority ),
            'unassigned_open'  => count( $unassigned ),
            'blocked_open'     => count( $blocked ),
            'recurring_tasks'  => $recurring,
            'attention'        => array(
                'overdue'       => self::compactMany( $overdue ),
                'due_today'     => self::compactMany( $due_today ),
                'due_next_7_days' => self::compactMany( $due_next_week ),
                'high_priority' => self::compactMany( $high_priority ),
                'blocked'       => self::compactMany( $blocked ),
                'unassigned'    => self::compactMany( $unassigned ),
            ),
        );
    }

    public static function workload( array $tasks, string $today ): array {
        $users = array();
        foreach ( $tasks as $task ) {
            if ( 'done' === ( $task['status'] ?? null ) ) {
                continue;
            }
            foreach ( self::numberIds( $task['assigned_user_ids'] ?? null ) as $user_id ) {
                if ( ! isset( $users[ $user_id ] ) ) {
                    $users[ $user_id ] = array(
                        'user_id'       => $user_id,
                        'open'          => 0,
                        'overdue'       => 0,
                        'high_priority' => 0,
                        'task_ids'      => array(),
                    );
                }
                ++$users[ $user_id ]['open'];
                if ( ( self::dateValue( $task['deadline'] ?? null ) ?? '9999-12-31' ) < $today ) {
                    ++$users[ $user_id ]['overdue'];
                }
                if ( (float) ( $task['priority'] ?? 0 ) >= 8 ) {
                    ++$users[ $user_id ]['high_priority'];
                }
                if ( count( $users[ $user_id ]['task_ids'] ) < 50 ) {
                    $users[ $user_id ]['task_ids'][] = (int) ( $task['id'] ?? 0 );
                }
            }
        }

        $result = array_values( $users );
        usort(
            $result,
            static fn( array $left, array $right ) => $right['open'] <=> $left['open'] ?: $right['overdue'] <=> $left['overdue']
        );
        return $result;
    }

    public static function deadlineReview( array $tasks, int $days, string $today ): array {
        $horizon  = self::addDays( $today, $days );
        $relevant = array();
        foreach ( $tasks as $task ) {
            if ( 'done' === ( $task['status'] ?? null ) ) {
                continue;
            }
            $deadline = self::dateValue( $task['deadline'] ?? null );
            if ( null !== $deadline && $deadline <= $horizon ) {
                $relevant[] = $task;
            }
        }
        usort(
            $relevant,
            static fn( array $left, array $right ) => strcmp( (string) ( $left['deadline'] ?? '' ), (string) ( $right['deadline'] ?? '' ) ) ?: ( (float) ( $right['priority'] ?? 0 ) <=> (float) ( $left['priority'] ?? 0 ) )
        );

        return array(
            'today'  => $today,
            'horizon' => $horizon,
            'days'   => $days,
            'count'  => count( $relevant ),
            'tasks'  => array_map( array( self::class, 'compactTask' ), $relevant ),
        );
    }

    private static function record( mixed $value ): array {
        return is_array( $value ) && ! array_is_list( $value ) ? $value : array();
    }

    private static function enabled( mixed $value ): bool {
        return true === $value || 1 === $value || '1' === $value;
    }

    private static function dateValue( mixed $value ): ?string {
        return is_string( $value ) && preg_match( '/^\d{4}-\d{2}-\d{2}/', $value ) ? substr( $value, 0, 10 ) : null;
    }

    private static function addDays( string $date, int $days ): string {
        $parsed = new \DateTimeImmutable( $date . 'T00:00:00+00:00' );
        return $parsed->modify( ( $days >= 0 ? '+' : '' ) . $days . ' days' )->format( 'Y-m-d' );
    }

    private static function countStatus( array $tasks, string $status ): int {
        return count( array_filter( $tasks, static fn( array $task ) => ( $task['status'] ?? null ) === $status ) );
    }

    private static function compactMany( array $tasks ): array {
        return array_map( array( self::class, 'compactTask' ), array_slice( $tasks, 0, 25 ) );
    }

    private static function compactTask( array $task ): array {
        $compact = array();
        foreach ( array( 'id', 'name', 'status', 'priority' ) as $key ) {
            if ( array_key_exists( $key, $task ) ) {
                $compact[ $key ] = $task[ $key ];
            }
        }
        $compact['deadline']                = $task['deadline'] ?? null;
        $compact['project_id']              = $task['project_id'] ?? null;
        $compact['project_name']            = $task['project_name'] ?? null;
        $compact['assigned_user_ids']       = self::numberIds( $task['assigned_user_ids'] ?? null );
        $compact['supervisor_user_ids']     = self::numberIds( $task['supervisor_user_ids'] ?? null );
        $compact['is_blocked']              = self::enabled( $task['is_blocked'] ?? null );
        $compact['is_recurring']            = self::enabled( $task['is_recurring'] ?? null );
        $compact['recurrence_series_id']    = $task['recurrence_series_id'] ?? null;
        $compact['recurrence_sequence']     = $task['recurrence_sequence'] ?? null;
        $compact['recurrence_scheduled_start'] = $task['recurrence_scheduled_start'] ?? null;
        return $compact;
    }
}
