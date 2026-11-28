<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\BarberUnavailability;
use App\Models\Service;
use App\Models\SiteSetting;
use App\Models\Turn;
use App\Models\User;
use App\Services\AttendanceVerificationService;
use App\Services\BusinessHours;
use App\Services\TurnQueueService;
use App\Services\TurnService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Huecos reales, cualquier barbero activo y coexistencia sin choques entre citas y turnos. */
class FlexibleAppointmentAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-28 10:00:00'));
    }

    private function hours(string $text = '8:00 a. m. - 8:00 p. m.'): void
    {
        $setting = SiteSetting::query()->firstOrCreate([], ['data' => []]);
        $data = $setting->data ?? [];
        foreach (['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'] as $day) {
            $data['hours_'.$day] = $text;
        }
        $setting->update(['data' => $data]);
    }

    private function barber(string $mode = 'citas'): User
    {
        return User::factory()->create(['role' => 'barbero', 'active' => true, 'attention_mode' => $mode]);
    }

    private function service(int $minutes = 30): Service
    {
        return Service::create(['name' => 'Servicio '.$minutes, 'price' => 20000, 'duration_minutes' => $minutes, 'active' => true]);
    }

    private function turn(User $barber, Service $service, string $name): Turn
    {
        return app(TurnService::class)->createFor($barber, [
            'service_id' => $service->id,
            'client_name' => $name,
            'client_phone' => '300 123 4567',
        ], notify: false, advanceQueue: false);
    }

    public function test_cualquier_barbero_activo_puede_recibir_cita_con_cualquier_servicio_activo(): void
    {
        $this->hours();
        $barber = $this->barber('llegada');
        $service = $this->service(45);
        $other = $this->service(15);
        $barber->offeredServices()->attach($other->id);

        $this->getJson(route('public.booking.slots', [
            'barber_id' => $barber->id,
            'service_id' => $service->id,
            'date' => '2026-11-28',
        ]))->assertOk()->assertJsonFragment(['times' => Appointment::availableTimes($barber, '2026-11-28', service: $service->id)]);

        $appointment = Appointment::reserveSlot([
            'barber_id' => $barber->id,
            'service_id' => $service->id,
            'client_name' => 'Cliente flexible',
            'appointment_date' => '2026-11-28',
            'appointment_time' => '15:00',
            'status' => 'confirmada',
        ]);

        $this->assertSame($barber->id, $appointment->barber_id);
        $this->assertSame($service->id, $appointment->service_id);
        $this->assertDatabaseHas('barber_services', ['barber_id' => $barber->id, 'service_id' => $other->id]);
        $this->assertDatabaseMissing('barber_services', ['barber_id' => $barber->id, 'service_id' => $service->id]);
    }

    public function test_las_duraciones_de_20_30_60_y_120_minutos_caben_en_un_hueco_irregular_exacto(): void
    {
        $this->hours();
        $date = '2026-11-30';
        $gapStart = '10:31';

        foreach ([20, 30, 60, 120] as $minutes) {
            $barber = $this->barber('llegada');
            $service = $this->service($minutes);
            $blocker = $this->service(30);
            $afterStart = Carbon::parse($date.' '.$gapStart)->addMinutes($minutes + 1)->format('H:i');

            foreach (['10:00', $afterStart] as $time) {
                Appointment::create([
                    'barber_id' => $barber->id,
                    'service_id' => $blocker->id,
                    'client_name' => 'Cita bloqueo '.$time,
                    'appointment_date' => $date,
                    'appointment_time' => $time,
                    'status' => 'confirmada',
                ]);
            }

            $slots = Appointment::availableTimes($barber, $date, service: $service->id);
            $this->assertContains($gapStart, $slots, "El servicio de {$minutes} minutos debe caber al inicio del hueco.");
            $this->assertNotContains('10:30', $slots);
            $this->assertNotContains($afterStart, $slots);

            $appointment = Appointment::reserveSlot([
                'barber_id' => $barber->id,
                'service_id' => $service->id,
                'client_name' => 'Cliente '.$minutes,
                'appointment_date' => $date,
                'appointment_time' => $gapStart,
                'status' => 'confirmada',
            ]);

            $this->assertSame($gapStart, $appointment->appointment_time);
            $this->assertSame($minutes, $appointment->durationMinutes());
        }
    }

    public function test_el_panel_de_citas_tambien_admite_barberos_de_llegada_y_cualquier_servicio(): void
    {
        $this->hours();
        $barber = $this->barber('llegada');
        $service = $this->service(120);
        $offered = $this->service(30);
        $barber->offeredServices()->attach($offered->id);

        $this->actingAs($barber)->get(route('appointments.create'))
            ->assertOk()->assertSee($service->name)->assertSee($barber->name);
        $this->get(route('appointments.index', ['date' => '2026-11-30']))->assertOk();

        $this->post(route('appointments.store'), [
            'barber_id' => $barber->id,
            'service_id' => $service->id,
            'client_name' => 'Cliente del panel',
            'appointment_date' => '2026-11-30',
            'appointment_time' => '10:31',
            'status' => 'confirmada',
        ])->assertRedirect(route('appointments.index', ['date' => '2026-11-30']))
            ->assertSessionHasNoErrors();

        $appointment = Appointment::where('barber_id', $barber->id)->firstOrFail();
        $this->assertSame($service->id, $appointment->service_id);
        $this->assertSame('2026-11-30', $appointment->appointment_date->toDateString());
        $this->assertSame('10:31', $appointment->appointment_time);
        $this->assertSame('confirmada', $appointment->status);
    }

    public function test_hoy_ofrece_el_primer_minuto_futuro_aunque_no_este_en_la_grilla(): void
    {
        $this->hours();
        $this->travelTo(Carbon::parse('2026-11-28 10:07:00'));
        $barber = $this->barber();

        $slots = Appointment::availableTimes($barber, '2026-11-28', service: $this->service(20)->id);

        $this->assertSame('10:08', $slots[0]);
        $this->assertContains('10:08', $slots);
    }

    public function test_ofrece_el_fin_de_un_bloqueo_aunque_no_este_en_la_grilla(): void
    {
        $this->hours();
        $barber = $this->barber();
        BarberUnavailability::create([
            'barber_id' => $barber->id,
            'date' => '2026-11-30',
            'start_time' => '13:10',
            'end_time' => '13:37',
        ]);

        $slots = Appointment::availableTimes($barber, '2026-11-30', service: $this->service(120)->id);

        $this->assertContains('13:37', $slots);
        $this->assertNotContains('13:10', $slots);
    }

    public function test_la_fila_de_turnos_respeta_una_cita_futura_sin_modificar_los_turnos_aceptados(): void
    {
        $this->hours();
        $barber = $this->barber('llegada');
        $service = $this->service(60);
        $appointment = Appointment::create([
            'barber_id' => $barber->id,
            'service_id' => $service->id,
            'client_name' => 'Cita fija',
            'appointment_date' => '2026-11-28',
            'appointment_time' => '12:00',
            'status' => 'confirmada',
        ]);
        $first = $this->turn($barber, $service, 'Primero');
        $second = $this->turn($barber, $service, 'Segundo');
        $before = Turn::query()->findMany([$first->id, $second->id])->map->only(['status', 'called_at', 'started_at', 'finished_at'])->all();

        $estimates = app(TurnQueueService::class)->estimates($barber->id);

        $this->assertSame('10:10', $estimates[$first->id]['start_at']->format('H:i'));
        $this->assertSame('11:10', $estimates[$first->id]['end_at']->format('H:i'));
        $this->assertSame('13:01', $estimates[$second->id]['call_at']->format('H:i'));
        $this->assertSame('13:11', $estimates[$second->id]['start_at']->format('H:i'));
        $this->assertSame($before, Turn::query()->findMany([$first->id, $second->id])->map->only(['status', 'called_at', 'started_at', 'finished_at'])->all());
        $this->assertSame('12:00', substr((string) $appointment->fresh()->appointment_time, 0, 5));
    }

    public function test_las_horas_de_cita_ocultan_los_turnos_ya_aceptados_y_liberan_su_fin(): void
    {
        $this->hours();
        $barber = $this->barber('llegada');
        $service = $this->service(60);
        $this->turn($barber, $service, 'En fila');

        $slots = Appointment::availableTimes($barber, '2026-11-28', service: $this->service(30)->id);

        $this->assertNotContains('10:30', $slots);
        $this->assertContains('11:11', $slots);
    }

    public function test_un_turno_nuevo_tambien_se_proyecta_despues_de_una_cita_futura(): void
    {
        $this->hours();
        $barber = $this->barber('llegada');
        $service = $this->service(60);
        Appointment::create([
            'barber_id' => $barber->id,
            'service_id' => $service->id,
            'client_name' => 'Cita fija',
            'appointment_date' => '2026-11-28',
            'appointment_time' => '10:30',
            'status' => 'confirmada',
        ]);

        $fit = app(BusinessHours::class)->turnFit($barber, $service);

        $this->assertTrue($fit['ok']);
        $this->assertSame('12:41', $fit['ends_at']->format('H:i'));
    }

    public function test_la_cola_no_llama_a_un_turno_que_se_cruza_con_una_cita(): void
    {
        $this->hours();
        $barber = $this->barber('llegada');
        $service = $this->service(60);
        Appointment::create([
            'barber_id' => $barber->id,
            'service_id' => $service->id,
            'client_name' => 'Cita fija',
            'appointment_date' => '2026-11-28',
            'appointment_time' => '10:30',
            'status' => 'confirmada',
        ]);
        $turn = $this->turn($barber, $service, 'Esperando');
        $queue = app(TurnQueueService::class);

        $queue->advance($barber->id);
        $this->assertSame('esperando', $turn->fresh()->status);

        $this->travelTo(Carbon::parse('2026-11-28 11:31:00'));
        $queue->advance($barber->id);
        $this->assertSame('llamado', $turn->fresh()->status);
        $this->assertSame('11:31', $turn->fresh()->called_at->format('H:i'));
    }

    public function test_una_cita_iniciada_tarde_sigue_bloqueando_su_duracion_real(): void
    {
        $this->hours();
        $barber = $this->barber();
        $service = $this->service(60);
        $appointment = Appointment::create([
            'barber_id' => $barber->id,
            'service_id' => $service->id,
            'client_name' => 'Cita tardía',
            'appointment_date' => '2026-11-28',
            'appointment_time' => '10:00',
            'status' => 'confirmada',
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->travelTo(Carbon::parse('2026-11-28 10:30:00'));

        app(AttendanceVerificationService::class)->verify($admin, $appointment, 'presente');

        $slots = Appointment::availableTimes($barber, '2026-11-28', service: $this->service(20)->id);
        $this->assertSame('11:31', $slots[0]);
        $this->assertNotContains('11:01', $slots);

        try {
            Appointment::reserveSlot([
                'barber_id' => $barber->id,
                'service_id' => $this->service(20)->id,
                'client_name' => 'No debe caber',
                'appointment_date' => '2026-11-28',
                'appointment_time' => '11:01',
                'status' => 'confirmada',
            ]);
            $this->fail('La cita no debe solaparse con el servicio que empezó tarde.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('appointment_time', $exception->errors());
        }
    }

    public function test_verificar_tarde_un_turno_llamado_no_libera_ni_oculta_mas_tiempo(): void
    {
        $this->hours();
        $barber = $this->barber('llegada');
        $service = $this->service(30);
        $turn = $this->turn($barber, $service, 'Turno llamado');
        $queue = app(TurnQueueService::class);
        $queue->advance($barber->id);
        $this->assertSame('llamado', $turn->fresh()->status);

        $this->travelTo(Carbon::parse('2026-11-28 10:35:00'));
        $before = Appointment::availableTimes($barber, '2026-11-28', service: $this->service(20)->id);
        $admin = User::factory()->create(['role' => 'admin']);
        app(AttendanceVerificationService::class)->verify($admin, $turn->fresh(), 'presente');
        $after = Appointment::availableTimes($barber, '2026-11-28', service: $this->service(20)->id);

        $this->assertSame('11:06', $before[0]);
        $this->assertSame($before, $after);
        $this->assertSame('10:35', $turn->fresh()->started_at->format('H:i'));
    }
}
