<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\StaffNotification;
use App\Models\Turn;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fila automática de turnos. Cada barbero tiene su propia fila independiente.
 *
 * Ciclo de un turno:  esperando -> llamado -> [verificación del administrador] -> atendiendo -> atendido
 *   - llamado:    se le avisó al cliente que puede pasar y corre el margen de llegada.
 *   - atendiendo: el administrador verificó "Llegó" y empieza a contar la duración real del servicio.
 *   - atendido:   al cumplirse la duración se cierra, se registra el ingreso y se llama al siguiente.
 *
 * "No llegó" cancela el turno llamado sin ingreso y permite avanzar la cola. No hay temporizadores
 * en memoria: las horas guardadas en called_at y started_at permiten reanudar la fila tras un reinicio.
 */
class TurnQueueService
{
    public const OPEN = ['esperando', 'llamado', 'atendiendo'];

    public function __construct(private ClientNotifier $notifier, private AttendedServiceRecorder $recorder)
    {
    }

    public function graceMinutes(): int
    {
        return max(0, (int) config('notificaciones.turn_grace_minutes', 10));
    }

    public function durationMinutes(Turn $turn): int
    {
        $minutes = (int) ($turn->service?->duration_minutes ?: 0);

        return $minutes > 0 ? $minutes : max(1, (int) config('notificaciones.default_service_minutes', 30));
    }

    public function expectedStart(Turn $turn): Carbon
    {
        return ($turn->called_at ?? $turn->updated_at ?? now())->copy()->addMinutes($this->graceMinutes());
    }

    /**
     * Cierra los turnos que quedaron abiertos en jornadas anteriores.
     *
     * La cola del día solo ve la fecha de hoy, pero además se marca el estado de cierre para que el
     * historial y la página del cliente reflejen que la jornada terminó. Se llama desde el programador
     * y también en el primer acceso del día, así funciona aunque el servidor estuviera apagado a medianoche.
     */
    public function closePreviousDays(?Carbon $today = null): int
    {
        $today = ($today ?? now())->toDateString();
        $closed = 0;

        $dates = DB::table('turns')
            ->whereDate('turn_date', '<', $today)
            ->whereIn('status', self::OPEN)
            ->distinct()
            ->pluck('turn_date');

        foreach ($dates as $date) {
            $day = Carbon::parse($date);
            $closed += DB::table('turns')
                ->whereDate('turn_date', $day->toDateString())
                ->whereIn('status', self::OPEN)
                ->update([
                    'status' => 'cancelado',
                    'finished_at' => $day->copy()->endOfDay(),
                    'updated_at' => now(),
                ]);
        }

        return $closed;
    }

    /** Avanza la fila de todos los barberos que tienen turnos abiertos hoy. Lo ejecuta el programador cada minuto. */
    public function advanceAll(): void
    {
        $this->closePreviousDays();

        Turn::query()
            ->whereDate('turn_date', now()->toDateString())
            ->whereIn('status', self::OPEN)
            ->distinct()
            ->pluck('barber_id')
            ->each(fn ($barberId) => $this->advance((int) $barberId));
    }

    /**
     * Revisa la fila de un barbero y hace lo que corresponda según la hora: iniciar el servicio del cliente llamado,
     * finalizar el servicio que ya cumplió su tiempo, llamar al siguiente y avisar al que sigue.
     * Es seguro llamarlo muchas veces: bloquea la fila del barbero y los avisos no se duplican.
     */
    public function advance(int $barberId, ?Turn $cancel = null): void
    {
        $auto = (bool) config('notificaciones.auto_queue', true);

        $events = DB::transaction(function () use ($barberId, $auto, $cancel) {
            $barber = User::whereKey($barberId)->lockForUpdate()->first();
            if (! $barber) {
                return [];
            }

            if ($cancel) {
                $turn = Turn::whereKey($cancel->id)->where('barber_id', $barberId)->lockForUpdate()->firstOrFail();
                if (! in_array('cancelar', ClientBookingActions::actions($turn), true)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['status' => 'Este turno ya no se puede cancelar.']);
                }
                $turn->update(['status' => 'cancelado', 'finished_at' => now()]);
                $this->notifier->turnCancelled($turn);
            }

            $now = now();
            $turns = $this->openTurns($barberId);
            $active = $turns->first(fn (Turn $t) => in_array($t->status, ['llamado', 'atendiendo'], true));
            $finishedPrevious = false;

            if ($auto && $active && $active->status === 'llamado' && $active->attendance_status === 'presente') {
                $active->update(['status' => 'atendiendo', 'started_at' => $active->started_at ?: $now]);
            }

            if ($auto && $active && $active->status === 'atendiendo' && ($active->attendance_status === 'presente' || $active->attendance_status === null)) {
                $startedAt = $active->started_at ?: $active->called_at ?: $active->updated_at;
                if ($now->gte($startedAt->copy()->addMinutes($this->durationMinutes($active)))) {
                    $active->update(['status' => 'atendido', 'finished_at' => $now]);
                    $this->recorder->sync($active, $active->payment_method);
                    $finished = $active;
                    $active = null;
                    $finishedPrevious = true;
                }
            }

            $waiting = $turns->filter(fn (Turn $t) => $t->status === 'esperando')->values();
            $events = isset($finished) ? [['finished', $finished, false]] : [];

            if ($auto && ! $active && $waiting->isNotEmpty() && ! $barber->isUnavailableAt($now->toDateString(), $now->format('H:i'))) {
                $next = $waiting->shift();
                $estimate = $this->estimates($barberId)[$next->id] ?? null;
                if ($estimate && $now->gte($estimate['call_at'])) {
                    $next->update([
                        'status' => 'llamado',
                        'called_at' => $now,
                        'attendance_status' => null,
                        'attendance_verified_at' => null,
                        'attendance_verified_by' => null,
                        'attendance_prompted_at' => null,
                        'started_at' => null,
                        'finished_at' => null,
                    ]);
                    $events[] = ['called', $next, $finishedPrevious];
                    $active = $next;
                }
            }

            if ($active && $waiting->isNotEmpty()) {
                $events[] = ['next', $waiting->first(), false];
            }

            return $events;
        });

        $this->dispatch($barberId, $events, true);
    }

    /** Botón "Llamar siguiente" del panel: sigue disponible, pero ya no es obligatorio. */
    public function callNextManually(User $barber): array
    {
        $result = DB::transaction(function () use ($barber) {
            User::whereKey($barber->id)->lockForUpdate()->first();
            $turns = $this->openTurns($barber->id);

            if ($called = $turns->firstWhere('status', 'llamado')) {
                return ['ok' => false, 'message' => "El turno #{$called->turn_number} está llamado. El administrador debe verificar si el cliente llegó o no llegó.", 'events' => []];
            }

            $events = [];
            $active = $turns->firstWhere('status', 'atendiendo');
            if ($active) {
                if ($active->attendance_status !== 'presente' && $active->attendance_status !== null) {
                    return ['ok' => false, 'message' => 'El servicio no puede avanzar sin verificar la llegada del cliente.', 'events' => []];
                }

                $startedAt = $active->started_at ?: $active->called_at ?: now();
                if (now()->lt($startedAt->copy()->addMinutes($this->durationMinutes($active)))) {
                    return ['ok' => false, 'message' => 'El servicio actual todavía está en curso. La cola avanzará al cumplirse su duración.', 'events' => []];
                }

                $active->update(['status' => 'atendido', 'finished_at' => now()]);
                $this->recorder->sync($active, $active->payment_method);
                $events[] = ['finished', $active, false];
            }

            $next = $turns->firstWhere('status', 'esperando');
            if (! $next) {
                return ['ok' => $events !== [], 'message' => $events !== [] ? 'Servicio finalizado. No hay más turnos esperando.' : "No hay turnos esperando para {$barber->name}.", 'events' => $events];
            }

            $estimate = $this->estimates($barber->id)[$next->id] ?? null;
            if (! $estimate || now()->lt($estimate['call_at'])) {
                return ['ok' => false, 'message' => 'Hay una cita reservada antes del próximo turno. La fila continuará automáticamente cuando quede libre.', 'events' => $events];
            }

            $next->update([
                'status' => 'llamado',
                'called_at' => now(),
                'attendance_status' => null,
                'attendance_verified_at' => null,
                'attendance_verified_by' => null,
                'attendance_prompted_at' => null,
                'started_at' => null,
                'finished_at' => null,
            ]);
            $events[] = ['called', $next, $events !== []];
            if ($after = $turns->first(fn (Turn $t) => $t->status === 'esperando' && $t->id !== $next->id)) {
                $events[] = ['next', $after, false];
            }

            return ['ok' => true, 'message' => "Llamando al turno #{$next->turn_number} de {$next->client_name}. Ya se le avisó.", 'events' => $events];
        });

        $this->dispatch($barber->id, $result['events']);

        return ['ok' => $result['ok'], 'message' => $result['message']];
    }

    /**
     * Posición y horas estimadas de cada turno en espera de un barbero.
     *
     * @return array<int, array{ahead:int, call_at:Carbon, start_at:Carbon, end_at:Carbon}>  indexado por id de turno
     */
    public function estimates(int $barberId): array
    {
        return $this->walkQueue($barberId)[0];
    }

    /**
     * Momento en que el barbero queda libre para llamar a un turno nuevo. Si se indica la duración,
     * busca el primer hueco donde el servicio completo tampoco se cruce con una cita fija.
     */
    public function freeAt(int $barberId, ?int $minutes = null, ?Carbon $now = null): Carbon
    {
        $now = $now ? $now->copy() : now();
        [, $cursor] = $this->walkQueue($barberId, null, $now);
        if ($minutes === null) {
            return $cursor;
        }

        return $this->fitTurn($cursor, max(1, $minutes), $this->appointmentRanges($barberId))['call_at'];
    }

    /**
     * Intervalos ocupados por la fila de hoy. La agenda los usa para no ofrecer citas dentro de
     * turnos ya aceptados; no cambia el estado ni las horas persistidas de ningún turno.
     *
     * @return list<array{0: Carbon, 1: Carbon}>
     */
    public function scheduledRanges(int $barberId, ?int $ignoreAppointmentId = null): array
    {
        $now = now();
        [$estimates] = $this->walkQueue($barberId, $ignoreAppointmentId, $now);
        $ranges = [];

        foreach ($this->openTurns($barberId) as $turn) {
            if ($turn->status === 'atendiendo') {
                $start = $turn->started_at ?: $turn->called_at ?: $now;
                $end = $start->copy()->addMinutes($this->durationMinutes($turn));
                if ($end->gt($now)) {
                    $ranges[] = [$now->copy(), $end];
                }
            } elseif ($turn->status === 'llamado') {
                $callAt = $turn->called_at ?: $now;
                $start = $this->expectedStart($turn);
                $end = ($start->gt($now) ? $start : $now->copy())->addMinutes($this->durationMinutes($turn));
                if ($end->gt($now)) {
                    $ranges[] = [$callAt->gt($now) ? $callAt->copy() : $now->copy(), $end];
                }
            } elseif (isset($estimates[$turn->id])) {
                $ranges[] = [$estimates[$turn->id]['call_at'], $estimates[$turn->id]['end_at']];
            }
        }

        usort($ranges, fn (array $a, array $b) => $a[0]->getTimestamp() <=> $b[0]->getTimestamp());

        return $ranges;
    }

    /** @return array{0: array<int, array{ahead:int, call_at:Carbon, start_at:Carbon, end_at:Carbon}>, 1: Carbon} */
    private function walkQueue(int $barberId, ?int $ignoreAppointmentId = null, ?Carbon $now = null): array
    {
        $now = $now ? $now->copy() : now();
        $grace = $this->graceMinutes();
        $cursor = $now->copy();
        $ahead = 0;
        $estimates = [];
        $appointments = $this->appointmentRanges($barberId, $ignoreAppointmentId);

        foreach ($this->openTurns($barberId) as $turn) {
            $duration = $this->durationMinutes($turn);

            if ($turn->status === 'atendiendo') {
                $end = ($turn->started_at ?: $turn->called_at ?: $now)->copy()->addMinutes($duration);
                $cursor = $end->gt($now) ? $end : $now->copy();
                $ahead++;
            } elseif ($turn->status === 'llamado') {
                $start = $this->expectedStart($turn);
                $end = ($start->gt($now) ? $start : $now->copy())->addMinutes($duration);
                $cursor = $end;
                $ahead++;
            } else {
                $window = $this->fitTurn($cursor, $duration, $appointments);
                $estimates[$turn->id] = [
                    'ahead' => $ahead,
                    'call_at' => $window['call_at'],
                    'start_at' => $window['start_at'],
                    'end_at' => $window['end_at'],
                ];
                $cursor = $window['end_at']->copy();
                $ahead++;
            }
        }

        return [$estimates, $cursor];
    }

    /**
     * Coloca un turno en el primer hueco libre. El margen de llegada también se respeta: no se
     * llama a un cliente si su servicio se cruzaría con una cita fija.
     *
     * @param list<array{0: Carbon, 1: Carbon}> $appointments
     * @return array{call_at: Carbon, start_at: Carbon, end_at: Carbon}
     */
    private function fitTurn(Carbon $cursor, int $minutes, array $appointments): array
    {
        $callAt = $cursor->copy();

        do {
            $conflict = null;
            $startAt = $callAt->copy()->addMinutes($this->graceMinutes());
            $endAt = $startAt->copy()->addMinutes($minutes);

            foreach ($appointments as [$appointmentStart, $appointmentEnd]) {
                if (BusinessHours::overlaps($callAt, $endAt, $appointmentStart, $appointmentEnd)) {
                    $conflict = $appointmentEnd;
                    break;
                }
            }

            if ($conflict !== null) {
                $callAt = $conflict->copy()->addMinutes(BusinessHours::GAP_MINUTES);
            }
        } while ($conflict !== null);

        return ['call_at' => $callAt, 'start_at' => $startAt, 'end_at' => $endAt];
    }

    /** Citas fijas de hoy que la fila debe respetar; una reprogramación puede excluir la propia. */
    private function appointmentRanges(int $barberId, ?int $ignoreAppointmentId = null): array
    {
        $date = now()->toDateString();

        return Appointment::query()
            ->with(['service', 'completionEvent'])
            ->where('barber_id', $barberId)
            ->whereDate('appointment_date', $date)
            ->where('status', '!=', 'cancelada')
            ->when($ignoreAppointmentId, fn ($query) => $query->whereKeyNot($ignoreAppointmentId))
            ->orderBy('appointment_time')
            ->get()
            ->map(fn (Appointment $appointment) => [$appointment->startsAt(), $appointment->occupiedUntil()])
            ->all();
    }

    /**
     * Avisa a los clientes cuyo turno empieza dentro de la ventana (15 minutos por defecto).
     * Se recalcula en cada pasada, así que si la fila se mueve el aviso se actualiza.
     */
    public function remindUpcoming(?int $windowMinutes = null): int
    {
        $windowMinutes = $windowMinutes ?? (int) config('notificaciones.turn_reminder_minutes', 15);
        $now = now();
        $sent = 0;

        $barberIds = Turn::query()
            ->where('status', 'esperando')
            ->whereDate('turn_date', $now->toDateString())
            ->distinct()
            ->pluck('barber_id');

        foreach ($barberIds as $barberId) {
            foreach ($this->estimates((int) $barberId) as $turnId => $estimate) {
                $minutes = (int) floor($now->diffInMinutes($estimate['start_at'], false));

                if ($minutes < 1 || $minutes > $windowMinutes) {
                    continue;
                }

                $turn = Turn::with(['barber', 'service'])->find($turnId);

                if (! $turn || $turn->status !== 'esperando') {
                    continue;
                }

                $this->notifier->turnStartingSoon($turn, $estimate['start_at'], $minutes);
                $sent++;
            }
        }

        return $sent;
    }

    private function openTurns(int $barberId)
    {
        return Turn::query()
            ->with(['service', 'barber'])
            ->where('barber_id', $barberId)
            ->whereDate('turn_date', now()->toDateString())
            ->whereIn('status', self::OPEN)
            ->orderBy('turn_number')
            ->get();
    }

    /** Guarda y envía los avisos fuera de la transacción (no se hacen llamadas de red con la fila bloqueada). */
    private function dispatch(int $barberId, array $events, bool $automatic = false): void
    {
        if ($events !== []) {
            $estimates = $this->estimates($barberId);
            $url = route('turns.index', [], false);
            foreach ($events as [$kind, $turn, $afterPrevious]) {
                if ($kind === 'finished') {
                    // Al cliente: gracias por la visita. Al equipo: el turno se cerró solo al cumplirse su tiempo.
                    $this->notifier->serviceThanks($turn);
                    StaffNotification::record('turn_finished', "Turno #{$turn->turn_number} finalizado automáticamente", "{$turn->client_name}: llegada verificada y tiempo del servicio cumplido".($turn->sale_id ? '. Se registró el ingreso.' : '.'), $url, $barberId);
                } elseif ($kind === 'called') {
                    $this->notifier->turnCalled($turn, $afterPrevious);
                    if ($automatic) {
                        StaffNotification::record('turn_called', "Turno #{$turn->turn_number} llamado: {$turn->client_name}", 'Se le avisó que puede pasar. Tiene '.$this->graceMinutes().' minutos para llegar.', $url, $barberId);
                    }
                } else {
                    $this->notifier->turnNext($turn, $estimates[$turn->id]['call_at'] ?? null);
                }
            }
        }

        $this->notifier->flush();
    }
}
