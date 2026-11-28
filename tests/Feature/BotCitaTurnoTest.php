<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\ClientNotification;
use App\Models\ConsentRecord;
use App\Models\Service;
use App\Models\SiteSetting;
use App\Models\StaffNotification;
use App\Models\Turn;
use App\Models\User;
use App\Models\WhatsAppConversation;
use App\Services\TurnQueueService;
use App\Services\WhatsApp\WhatsappBotService;
use App\Support\ClientServiceAccess;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Cita y turno van por caminos separados:
 *  - en el bot, "1. Agendar una cita" muestra cualquier barbero activo y "2. Tomar un turno" solo los de llegada;
 *  - en el panel, el módulo Turnos solo maneja turnos (las citas viven en el módulo Citas).
 */
class BotCitaTurnoTest extends TestCase
{
    use RefreshDatabase;

    private User $deCita;

    private User $deTurno;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-18 10:00:00')); // miércoles, en horario
        config([
            'services.whatsapp.driver' => 'evolution',
            'services.evolution.url' => 'https://evolution.test',
            'services.evolution.apikey' => 'global-key',
            'services.evolution.webhook_secret' => 'hook',
            'services.evolution.instance' => 'barberia',
            'services.evolution.bot_enabled' => true,
        ]);
        Http::fake(['evolution.test/*' => Http::response(['created' => true])]);

        Service::create(['name' => 'Corte', 'price' => 20000, 'duration_minutes' => 30, 'active' => true]);
        $this->deCita = User::factory()->create(['name' => 'Andres Cita', 'role' => 'barbero', 'attention_mode' => 'citas', 'active' => true]);
        $this->deTurno = User::factory()->create(['name' => 'Carlos Turno', 'role' => 'barbero', 'attention_mode' => 'llegada', 'active' => true]);
    }

    private function escribir(string $text, string $jid = '573001234567@s.whatsapp.net', array $extra = []): string
    {
        $before = count(Http::recorded());
        $this->postJson('/webhook/evolution', ['event' => 'messages.upsert', 'apikey' => 'hook', 'data' => array_merge([
            'key' => ['remoteJid' => $jid, 'fromMe' => false, 'id' => 'T'.(++$this->n)],
            'pushName' => 'Ana', 'message' => ['conversation' => $text], 'messageTimestamp' => now()->getTimestamp(),
        ], $extra)])->assertOk();

        return (string) (Http::recorded()->slice($before)->last()[0]['text'] ?? '');
    }

    public function test_el_menu_ofrece_cita_y_turno_por_separado(): void
    {
        $menu = $this->escribir('hola');

        $this->assertStringContainsString('1. 📅 Agendar una cita', $menu);
        $this->assertStringContainsString('2. 🎟️ Tomar un turno', $menu);
    }

    public function test_confirmar_en_whatsapp_actualiza_la_pwa_pero_el_historial_espera_la_llegada_real(): void
    {
        $booking = $this->post(route('public.booking.appointment'), [
            'barber_id' => $this->deCita->id,
            'service_id' => Service::firstOrFail()->id,
            'client_name' => 'Ana desde la PWA',
            'client_phone' => '300 123 4567',
            'payment_method' => 'efectivo',
            'whatsapp_consent' => 1,
            'appointment_date' => '2026-11-19',
            'appointment_time' => '10:00',
        ])->assertRedirect(route('my-services.index'));
        $this->withCookie('mis_servicios', $booking->getCookie('mis_servicios')->getValue());
        $this->get('/mis-servicios')->assertSee('Pendiente')->assertSee('data-action="confirmar"', false);

        $this->assertStringContainsString('quedó *confirmada*', $this->escribir('sí'));
        $this->assertNotNull(Appointment::firstOrFail()->attendance_confirmed_at);
        $this->get('/mis-servicios', ['X-Service-List' => '1'])->assertOk()
            ->assertSee('Confirmada')->assertDontSee('data-action="confirmar"', false);

        $this->flushSession();
        $this->get('/?source=pwa')->assertSee('Mis servicios');
        $this->get('/mis-servicios')->assertSee('Ana desde la PWA')->assertSee('Confirmada');

        $this->travelTo(Carbon::parse('2026-11-19 10:31:00'));
        $this->assertSame(0, app(\App\Services\AttendanceAutomation::class)->finishVerifiedAppointments());
        $this->assertDatabaseCount('sales', 0);
        $this->get('/mis-servicios')->assertSee('Confirmada')->assertDontSee('Citas anteriores');

        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $appointment = Appointment::firstOrFail();
        $this->actingAs($admin)->patch(route('appointments.attendance', $appointment), ['decision' => 'presente'])->assertRedirect();
        $this->travel(30)->minutes();
        $this->assertSame(1, app(\App\Services\AttendanceAutomation::class)->finishVerifiedAppointments());
        $this->get('/mis-servicios')->assertSeeInOrder(['Historial', 'Citas anteriores', 'Atendida', 'Ana desde la PWA']);
    }

    public function test_historial_de_whatsapp_disponible_solo_en_dispositivos_vinculados(): void
    {
        $service = Service::firstOrFail();
        $web = $this->post(route('public.booking.appointment'), [
            'barber_id' => $this->deCita->id, 'service_id' => $service->id,
            'client_name' => 'Reserva de la PWA', 'client_phone' => '300 123 4567',
            'payment_method' => 'efectivo', 'appointment_date' => '2026-11-19', 'appointment_time' => '10:00',
        ])->assertRedirect(route('my-services.index'));
        $original = $web->getCookie('mis_servicios')->getValue();
        $this->withCookie('mis_servicios', $original);

        $past = ['barber_id' => $this->deCita->id, 'service_id' => $service->id,
            'client_phone' => '573001234567', 'appointment_date' => '2026-11-17', 'status' => 'atendida'];
        $legacy = Appointment::create($past + ['client_name' => 'Cita antigua del bot', 'appointment_time' => '10:00']);
        ConsentRecord::grant($legacy, 'tratamiento_reserva', 'whatsapp_bot');
        Appointment::create($past + ['client_name' => 'Cita ajena sin vincular', 'appointment_time' => '11:00']);
        $this->get('/')->assertDontSee('historial-whatsapp', false);
        $this->get('/mis-servicios')->assertDontSee('Cita antigua del bot')->assertSee('Reserva de la PWA')
            ->assertDontSee('Abrir WhatsApp')->assertDontSee('Actualizar mi historial')
            ->assertDontSee('Envía el mensaje preparado')->assertDontSee('Vincular historial de WhatsApp');

        $confirm = route('my-services.whatsapp.confirm');
        $finish = route('my-services.whatsapp.finish');
        $this->get($confirm)->assertNotFound();
        $this->post($finish)->assertNotFound();
        $link = $this->enlaceDeHistorial();
        $this->get($link)->assertRedirect($confirm);
        $this->get($confirm)->assertOk()->assertSee('Vincular este dispositivo')->assertSee('4567')->assertDontSee('573001234567');
        $this->assertDatabaseCount('guest_credentials', 1);
        $this->get('/mis-servicios')->assertDontSee('Cita antigua del bot');
        $linked = $this->post($finish)->assertRedirect(route('my-services.index'));
        $this->get($link)->assertNotFound();
        $this->withCookie('mis_servicios', $linked->getCookie('mis_servicios')->getValue());
        $this->get('/mis-servicios')->assertSee('Cita antigua del bot')->assertDontSee('Cita ajena sin vincular')
            ->assertDontSee('Actualizar mi historial');

        $this->escribir(WhatsappBotService::TURN_REQUEST);
        $this->escribir('Ana turno WhatsApp');
        $this->escribir('1');
        $this->escribir('1');
        $this->escribir('sí');
        $turn = Turn::firstOrFail();
        $this->assertSame('573001234567', $turn->history_whatsapp_phone);
        $turn->update(['status' => 'atendido']);
        $this->flushSession();
        $this->get('/mis-servicios')->assertSee('Cita antigua del bot')->assertSee('Ana turno WhatsApp')->assertSee('Turnos anteriores');

        $this->withCookie('mis_servicios', $original);
        $this->get('/mis-servicios')->assertDontSee('Cita antigua del bot')->assertSee('Reserva de la PWA');
        $this->withCookie('mis_servicios', '');
        $this->get('/mis-servicios')->assertDontSee('Cita antigua del bot')->assertDontSee('Reserva de la PWA');

        $this->get($this->enlaceDeHistorial())->assertRedirect($confirm);
        $other = $this->post($finish)->assertRedirect(route('my-services.index'));
        $this->withCookie('mis_servicios', $other->getCookie('mis_servicios')->getValue());
        $this->get('/mis-servicios')->assertSee('Cita antigua del bot')->assertSee('Reserva de la PWA')
            ->assertSee('Ana turno WhatsApp')->assertDontSee('Cita ajena sin vincular');
    }

    public function test_primer_ingreso_desde_el_formulario_recupera_citas_y_turnos_del_bot(): void
    {
        $this->reservarCitaA('2026-11-18 10:10:00');
        foreach ([WhatsappBotService::TURN_REQUEST, 'Ana turno WhatsApp', '1', '1', 'sí'] as $message) {
            $this->escribir($message, '573001234567:7@s.whatsapp.net');
        }
        $cita = Appointment::sole();
        $turno = Turn::sole();
        $this->assertSame($cita->history_whatsapp_phone, $turno->history_whatsapp_phone);
        $this->assertEquals(20000, $cita->service_price);
        $this->assertEquals(20000, $turno->service_price);

        $confirm = route('my-services.whatsapp.confirm');
        $finish = route('my-services.whatsapp.finish');
        $this->get(route('public.booking'))->assertSee('data-history-phone="appointmentPhone"', false)
            ->assertSee('data-history-phone="turnPhone"', false);
        $this->post($finish, ['intent' => 'lookup', 'client_phone' => '(300) 123-4567'])->assertRedirect($confirm);
        $screen = $this->get($confirm)->assertOk()->assertSee('4567');
        parse_str(parse_url($screen->viewData('chatUrl'), PHP_URL_QUERY), $params);
        $this->escribir($params['text'], '13001234567@s.whatsapp.net');
        $this->post($finish)->assertSessionHasErrors('whatsapp')->assertCookieMissing('mis_servicios');
        $this->get('/mis-servicios')->assertDontSee('Miguel Torres')->assertDontSee('Ana turno WhatsApp');

        $this->escribir($params['text']);
        $linked = $this->post($finish)->assertRedirect(route('my-services.index'));
        $this->withCookie('mis_servicios', $linked->getCookie('mis_servicios')->getValue());
        $this->get('/mis-servicios')->assertViewHas('activeCitas', fn ($rows) => $rows->contains($cita))
            ->assertViewHas('activeTurns', fn ($rows) => $rows->contains($turno));
        $cita->update(['status' => 'atendida']);
        $turno->update(['status' => 'atendido']);
        $this->get('/mis-servicios', ['X-Service-List' => '1'])
            ->assertViewHas('historyAppointments', fn ($rows) => $rows->contains($cita))
            ->assertViewHas('historyTurns', fn ($rows) => $rows->contains($turno))
            ->assertViewHas('hasActive', false);
        $this->post($finish, ['intent' => 'lookup', 'client_phone' => '+57 300 123 4567'])
            ->assertRedirect(route('my-services.index'));
        $this->assertDatabaseCount('appointments', 1);
        $this->assertDatabaseCount('turns', 1);
    }

    public function test_la_consulta_desde_la_pwa_vence_y_respeta_el_indicativo_internacional(): void
    {
        $confirm = route('my-services.whatsapp.confirm');
        $finish = route('my-services.whatsapp.finish');
        $lookup = ['intent' => 'lookup', 'client_phone' => '+45 3212 4567'];
        $this->post($finish, $lookup)->assertRedirect($confirm);
        parse_str(parse_url($this->get($confirm)->viewData('chatUrl'), PHP_URL_QUERY), $params);
        $this->escribir($params['text'], '574532124567@s.whatsapp.net');
        $this->post($finish)->assertSessionHasErrors('whatsapp')->assertCookieMissing('mis_servicios');
        $this->travel(11)->minutes();
        $this->post($finish)->assertRedirect(route('public.booking'))->assertCookieMissing('mis_servicios');
        $this->post($finish, $lookup)->assertRedirect($confirm);
        parse_str(parse_url($this->get($confirm)->viewData('chatUrl'), PHP_URL_QUERY), $new);
        $this->escribir($params['text'], '4532124567@s.whatsapp.net');
        $this->post($finish)->assertSessionHasErrors('whatsapp')->assertCookieMissing('mis_servicios');
        $this->escribir($new['text'], '4532124567@s.whatsapp.net');
        $this->post($finish)->assertRedirect(route('my-services.index'))->assertCookie('mis_servicios');
        $this->assertDatabaseHas('guest_credentials', ['whatsapp_phone' => '4532124567']);
    }

    public function test_migracion_recupera_reservas_antiguas_solo_con_evidencia_del_bot(): void
    {
        $base = ['barber_id' => $this->deCita->id, 'client_phone' => '(300) 123-4567',
            'client_name' => 'Ana', 'appointment_date' => '2026-11-16', 'status' => 'atendida'];
        $old = Appointment::create($base + ['appointment_time' => '10:00']);
        $unverified = Appointment::create($base + ['appointment_time' => '11:00']);
        $turn = Turn::create(['barber_id' => $this->deTurno->id, 'client_phone' => '+1 300 123 4567',
            'client_name' => 'Otra persona', 'turn_date' => '2026-11-16', 'turn_number' => 1, 'status' => 'atendido']);
        ConsentRecord::grant($old, 'tratamiento_reserva', 'whatsapp_bot');
        ConsentRecord::grant($turn, 'tratamiento_reserva', 'whatsapp_bot');
        $migration = require database_path('migrations/2026_11_26_000005_normalize_bot_history_phones.php');
        $migration->up();
        $migration->up();
        $this->assertSame('573001234567', $old->fresh()->history_whatsapp_phone);
        $this->assertSame('13001234567', $turn->fresh()->history_whatsapp_phone);
        $this->assertNull($unverified->fresh()->history_whatsapp_phone);
    }

    public function test_el_enlace_privado_del_historial_vence_sin_vincular_el_dispositivo(): void
    {
        $link = $this->enlaceDeHistorial();
        $this->get($link)->assertRedirect(route('my-services.whatsapp.confirm'));
        $this->travel(11)->minutes();

        $this->get($link)->assertNotFound();
        $this->post(route('my-services.whatsapp.finish'))->assertNotFound()->assertCookieMissing('mis_servicios');
    }

    private function enlaceDeHistorial(): string
    {
        $reply = $this->escribir('Vincular historial');
        $this->assertStringContainsString('enlace privado', $reply);
        $this->assertSame(1, preg_match('~https?://\S+/whatsapp/conectar/[A-Za-z0-9]{48}$~', $reply, $link));

        return $link[0];
    }

    public function test_agendar_cita_muestra_todos_los_barberos_activos_sin_prometer_menos_espera(): void
    {
        $this->escribir('hola');
        $this->escribir('1');            // agendar cita
        $this->escribir('Ana Gomez');    // nombre
        $barberos = $this->escribir('1'); // servicio

        $this->assertStringContainsString('Andres Cita', $barberos);
        $this->assertStringContainsString('Carlos Turno', $barberos);
        $this->assertStringNotContainsString('menos espera', $barberos);

        $fechas = $this->escribir('1'); // barbero
        $this->assertStringContainsString('Selecciona la fecha', $fechas);
        $this->assertSame(0, Turn::count());
    }

    public function test_cita_por_el_bot_a_pocos_minutos_se_confirma_sola_con_su_propio_mensaje(): void
    {
        $this->travelTo(Carbon::parse('2026-11-18 10:23:00')); // el primer minuto futuro libre es 10:24 (1 minuto)

        $this->escribir('hola');
        $this->escribir('1');            // agendar cita
        $this->escribir('Miguel Torres'); // nombre
        $this->escribir('1');            // servicio
        $fechas = $this->escribir('1');  // barbero
        $horas = $this->escribir('1');   // hoy
        $this->assertStringContainsString('10:24', $horas);
        $this->escribir('1');            // 10:24
        $listo = $this->escribir('1');   // confirmar la reserva

        $cita = Appointment::firstOrFail();
        $this->assertSame('10:24', $cita->appointment_time);
        $this->assertSame('confirmada', $cita->status);
        $this->assertStringContainsString('en este momento y ya quedó confirmada automáticamente', $listo);
        $this->assertStringContainsString('no necesitas responder', $listo);
        $this->assertStringNotContainsString('30 minutos antes', $listo);
        $this->assertStringContainsString('Miguel Torres', $listo);
    }

    public function test_el_bot_no_confirma_una_cita_cuya_hora_paso_mientras_se_revisaba(): void
    {
        $this->escribir('hola');
        $this->escribir('1');
        $this->escribir('Miguel Torres');
        $this->escribir('1');
        $this->escribir('1');
        $horas = $this->escribir('1');
        $this->assertStringContainsString('10:01', $horas);
        $this->escribir('1'); // selecciona 10:01 y abre la revisión

        $this->travelTo(Carbon::parse('2026-11-18 10:05:00'));
        $respuesta = $this->escribir('1'); // confirmar después de que pasó la hora

        $this->assertStringContainsString('ya no se encuentra disponible', $respuesta);
        $this->assertSame(0, Appointment::count());
    }

    /** Reserva por el chat a las $now; devuelve [mensaje final, textos de horas]. */
    private function reservarCitaA(string $now): array
    {
        $this->travelTo(Carbon::parse($now));
        $this->escribir('hola');
        $this->escribir('1');
        $this->escribir('Miguel Torres');
        $this->escribir('1');
        $this->escribir('1');
        $horas = $this->escribir('1');
        $this->escribir('1');

        return [$this->escribir('1'), $horas];
    }

    public function test_cita_a_20_minutos_no_promete_otro_aviso_porque_ya_salio(): void
    {
        [$listo, $horas] = $this->reservarCitaA('2026-11-18 10:10:00'); // 10:30 → faltan 20 minutos
        $this->assertStringContainsString('10:30', $horas);

        $this->assertStringContainsString('👤 *Cliente:* Miguel Torres', $listo);
        $this->assertStringNotContainsString('Te enviaremos un recordatorio', $listo);
        $this->assertStringNotContainsString('En un momento te llegará', $listo);
        $this->assertStringNotContainsString('A nombre de', $listo);
        // Un solo mensaje: el cliente acaba de confirmar en el chat, no se le pregunta otra vez con el recordatorio.
        Http::assertNotSent(fn ($request) => str_contains((string) ($request['text'] ?? ''), '¿Deseas mantener tu reserva?'));
    }

    public function test_cita_con_tiempo_si_promete_el_recordatorio_de_30_minutos(): void
    {
        [$listo] = $this->reservarCitaA('2026-11-18 08:00:00'); // primera hora libre: 9:00 (falta 1 hora)
        $cita = Appointment::firstOrFail();

        $this->assertGreaterThan(30, now()->diffInMinutes($cita->startsAt(), false));
        $this->assertSame('573001234567', $cita->history_whatsapp_phone);
        $this->assertNotNull($cita->attendance_confirmed_at);
        $this->assertStringContainsString('30 minutos antes', $listo);
        $this->assertStringContainsString('👤 *Cliente:* Miguel Torres', $listo);
    }

    public function test_un_username_puede_agendar_cita_con_telefono_manual_sin_verificar_identidad(): void
    {
        $jid = 'juan@s.whatsapp.net';
        $this->escribir('hola', $jid);
        $this->escribir('1', $jid);
        $this->assertStringContainsString('nombre y apellido', $this->escribir('1', $jid));
        $this->assertStringContainsString('teléfono de contacto', $this->escribir('Juan Perez', $jid));
        $this->assertStringContainsString('no parece válido', $this->escribir('este no es un numero', $jid));
        $this->escribir('+57 300 999 8877', $jid);
        $this->escribir('1', $jid); // servicio
        $this->escribir('1', $jid); // barbero
        $this->escribir('1', $jid); // hoy
        $this->escribir('1', $jid); // primer horario
        $this->escribir('1', $jid); // confirmar

        $cita = Appointment::sole();
        $this->assertSame('+573009998877', $cita->client_phone);
        $this->assertNull($cita->history_whatsapp_phone);
        $this->assertFalse($cita->whatsapp_consent);
        $this->assertDatabaseHas('consent_records', [
            'subject_type' => $cita->getMorphClass(), 'subject_id' => $cita->id,
            'purpose' => 'tratamiento_reserva', 'channel' => 'whatsapp_manual',
        ]);
        $this->assertDatabaseMissing('consent_records', [
            'subject_type' => $cita->getMorphClass(), 'subject_id' => $cita->id,
            'purpose' => 'avisos_whatsapp',
        ]);
        $this->assertSame(0, ClientNotification::query()
            ->where('notifiable_type', $cita->getMorphClass())->where('notifiable_id', $cita->id)
            ->where('channel', 'whatsapp')->count());

        $conversation = WhatsAppConversation::query()->firstOrFail();
        $this->assertNull($conversation->phone);
        $this->assertSame('juan', $conversation->username);
        $this->assertSame($jid, $conversation->jid);

        // Escribir el número de otra persona no vincula su historial a este chat.
        Appointment::create([
            'barber_id' => $this->deCita->id, 'service_id' => Service::firstOrFail()->id,
            'client_name' => 'Reserva Privada Ajena', 'client_phone' => '3009998877',
            'history_whatsapp_phone' => '573009998877', 'appointment_date' => now()->addDay()->toDateString(),
            'appointment_time' => '11:00:00', 'status' => 'atendida',
        ]);
        $reply = $this->escribir('Vincular historial', $jid);
        $this->assertStringContainsString('número de teléfono real', $reply);
        $this->assertStringNotContainsString('Reserva Privada Ajena', $reply);
        $this->assertNull($conversation->fresh()->phone);
    }

    public function test_un_lid_con_username_puede_pedir_turno_con_telefono_manual(): void
    {
        $jid = '555555555555570@lid';
        $extra = ['username' => 'Juan'];
        $this->escribir('hola', $jid, $extra);
        $this->escribir('2', $jid, $extra);
        $this->assertStringContainsString('teléfono de contacto', $this->escribir('Juan Perez', $jid, $extra));
        $this->escribir('300 999 8877', $jid, $extra);
        $this->escribir('1', $jid, $extra); // servicio
        $this->escribir('1', $jid, $extra); // barbero
        $this->escribir('1', $jid, $extra); // confirmar

        $turno = Turn::sole();
        $this->assertSame('+573009998877', $turno->client_phone);
        $this->assertNull($turno->history_whatsapp_phone);
        $this->assertFalse($turno->whatsapp_consent);
        $this->assertDatabaseHas('consent_records', [
            'subject_type' => $turno->getMorphClass(), 'subject_id' => $turno->id,
            'purpose' => 'tratamiento_reserva', 'channel' => 'whatsapp_manual',
        ]);
        $this->assertSame(0, ClientNotification::query()
            ->where('notifiable_type', $turno->getMorphClass())->where('notifiable_id', $turno->id)
            ->where('channel', 'whatsapp')->count());
        Http::assertNotSent(fn ($request) => ($request['number'] ?? null) === '573009998877');
        Http::assertSent(fn ($request) => ($request['number'] ?? null) === $jid);

        $conversation = WhatsAppConversation::query()->firstOrFail();
        $this->assertNull($conversation->phone);
        $this->assertSame('juan', $conversation->username);
        $this->assertSame($jid, $conversation->jid);
    }

    public function test_el_telefono_manual_no_abre_historial_ni_reservas_a_otro_whatsapp(): void
    {
        $service = Service::create(['name' => 'Servicio Manual Secreto', 'price' => 20000, 'duration_minutes' => 30, 'active' => true]);
        $appointment = Appointment::create([
            'barber_id' => $this->deCita->id, 'service_id' => $service->id,
            'client_name' => 'Cliente Manual', 'client_phone' => '3009998877',
            'appointment_date' => now()->addDay()->toDateString(), 'appointment_time' => '10:00:00',
            'status' => 'confirmada', 'whatsapp_consent' => false,
        ]);
        ConsentRecord::grant($appointment, 'tratamiento_reserva', 'whatsapp_manual');
        $turn = Turn::create([
            'barber_id' => $this->deTurno->id, 'service_id' => $service->id,
            'client_name' => 'Cliente Manual', 'client_phone' => '3009998877',
            'turn_date' => now()->toDateString(), 'turn_number' => 1,
            'status' => 'esperando', 'whatsapp_consent' => false,
        ]);
        ConsentRecord::grant($turn, 'tratamiento_reserva', 'whatsapp_manual');
        $jid = '573009998877@s.whatsapp.net';

        $this->escribir('hola', $jid);
        $this->escribir('5', $jid);
        $this->assertStringContainsString('no encontramos citas ni turnos activos', $this->escribir('1', $jid));
        $this->escribir('hola', $jid);
        $this->escribir('5', $jid);
        $this->assertStringContainsString('no encontramos citas ni turnos activos', $this->escribir('2', $jid));

        $appointment->update(['status' => 'atendida']);
        $turn->update(['status' => 'atendido']);
        $this->escribir('hola', $jid);
        $this->escribir('5', $jid);
        $history = $this->escribir('3', $jid);
        $this->assertStringContainsString('Aún no registramos visitas', $history);
        $this->assertStringNotContainsString('Servicio Manual Secreto', $history);

        // La vinculación explícita sí habilita la consulta desde el número verificado.
        $appointment->update(['status' => 'confirmada', 'history_whatsapp_phone' => '573009998877']);
        $turn->update(['status' => 'esperando', 'history_whatsapp_phone' => '573009998877']);
        $this->escribir('hola', $jid);
        $this->escribir('5', $jid);
        $this->assertStringContainsString('Tu próxima cita', $this->escribir('1', $jid));
        $this->escribir('hola', $jid);
        $this->escribir('5', $jid);
        $this->assertStringContainsString('Servicio Manual Secreto', $this->escribir('2', $jid));
    }

    public function test_el_bot_muestra_horas_segun_la_duracion_del_servicio(): void
    {
        SiteSetting::create(['data' => ['hours_wed' => '09:00 - 20:00']]);
        Service::create(['name' => 'Corte largo', 'price' => 30000, 'duration_minutes' => 90, 'active' => true]);

        $this->escribir('hola');
        $this->escribir('1');
        $this->escribir('Ana Gomez');
        $this->escribir('2'); // servicio de 90 minutos
        $this->escribir('1'); // barbero
        $horas = $this->escribir('1'); // hoy; muestra horas según la duración

        $this->assertStringContainsString('6:30 p. m.', $horas);
        $this->assertStringNotContainsString('7:00 p. m.', $horas);
        $this->assertStringNotContainsString('7:30 p. m.', $horas);
        $this->assertSame('18:30', last(Cache::get('wa.bot.flow.573001234567')['data']['slots']));
    }

    public function test_el_bot_muestra_el_tiempo_liberado_por_una_cita_finalizada_antes(): void
    {
        SiteSetting::create(['data' => ['hours_wed' => '09:00 - 20:00']]);
        $long = Service::create(['name' => 'Corte largo', 'price' => 100000, 'duration_minutes' => 130, 'active' => true]);
        $appointment = Appointment::create([
            'barber_id' => $this->deCita->id,
            'service_id' => $long->id,
            'service_price' => 100000,
            'client_name' => 'Cita que terminó temprano',
            'client_phone' => '3001234567',
            'appointment_date' => '2026-11-18',
            'appointment_time' => '10:00',
            'status' => 'confirmada',
            'attendance_status' => 'presente',
            'started_at' => '2026-11-18 10:00:00',
        ]);

        $this->travelTo(Carbon::parse('2026-11-18 11:30:00'));
        $appointment->update(['status' => 'atendida']); // 130 previstos, 90 reales: quedan 40 libres.

        $this->escribir('hola');
        $this->escribir('1');
        $this->escribir('Ana Gomez');
        $this->escribir('2'); // servicio de 130 minutos
        $this->escribir('1'); // barbero
        $horas = $this->escribir('1'); // hoy

        $this->assertStringContainsString('11:31 a. m.', $horas);
        $this->assertContains('11:31', Cache::get('wa.bot.flow.573001234567')['data']['slots']);
    }

    public function test_ampliar_el_cierre_actualiza_las_horas_de_un_flujo_abierto(): void
    {
        $setting = SiteSetting::create(['data' => ['hours_wed' => '09:00 - 18:00']]);
        $this->escribir('hola');
        $this->escribir('1');
        $this->escribir('Ana Gomez');
        $this->escribir('1');
        $this->escribir('1'); // barbero; queda en la lista de fechas

        $setting->update(['data' => array_merge($setting->data, ['hours_wed' => '09:00 - 22:00'])]);
        $horas = $this->escribir('1'); // vuelve a calcular al elegir la fecha

        $this->assertStringContainsString('9:30 p. m.', $horas);
        $this->assertSame('21:30', last(Cache::get('wa.bot.flow.573001234567')['data']['slots']));
    }

    public function test_reducir_el_cierre_rechaza_una_hora_que_ya_no_cabe(): void
    {
        $setting = SiteSetting::create(['data' => ['hours_wed' => '09:00 - 22:00']]);
        $this->escribir('hola');
        $this->escribir('1');
        $this->escribir('Ana Gomez');
        $this->escribir('1');
        $this->escribir('1');
        $this->escribir('1'); // hoy
        $slots = Cache::get('wa.bot.flow.573001234567')['data']['slots'];
        $opcion = array_search('21:30', $slots, true) + 1;

        $setting->update(['data' => array_merge($setting->data, ['hours_wed' => '09:00 - 18:00'])]);
        $reply = $this->escribir((string) $opcion);

        $this->assertStringContainsString('disponibilidad cambió', $reply);
        $this->assertStringNotContainsString('9:30 p. m.', $reply);
        $this->assertSame('17:30', last(Cache::get('wa.bot.flow.573001234567')['data']['slots']));
        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_reintentar_una_opcion_invalida_actualiza_las_horas(): void
    {
        $setting = SiteSetting::create(['data' => ['hours_wed' => '09:00 - 22:00']]);
        $this->escribir('hola');
        Cache::put('wa.bot.flow.573001234567', [
            'step' => 'book_time',
            'data' => [
                'barber_id' => $this->deCita->id,
                'service_id' => Service::firstOrFail()->id,
                'date' => now()->toDateString(),
                'slots' => ['21:30'],
            ],
            'history' => [],
        ], now()->addMinutes(30));

        $this->assertStringContainsString('No hemos podido identificar', $this->escribir('999'));
        $setting->update(['data' => array_merge($setting->data, ['hours_wed' => '09:00 - 18:00'])]);
        $reply = $this->escribir('1');

        $this->assertStringNotContainsString('9:30 p. m.', $reply);
        $this->assertSame('book_time', Cache::get('wa.bot.flow.573001234567')['step']);
        $this->assertSame('17:30', last(Cache::get('wa.bot.flow.573001234567')['data']['slots']));
    }

    public function test_una_cita_ocupada_mientras_se_confirmaba_no_se_duplica(): void
    {
        $this->escribir('hola');
        $this->escribir('1');
        $this->escribir('Ana Gomez');
        $this->escribir('1');
        $this->escribir('1');
        $this->escribir('1');
        $this->escribir('1'); // deja la confirmación abierta
        $flow = Cache::get('wa.bot.flow.573001234567');

        Appointment::reserveSlot([
            'barber_id' => $this->deCita->id, 'service_id' => Service::firstOrFail()->id,
            'client_name' => 'Otro Cliente', 'appointment_date' => $flow['data']['date'],
            'appointment_time' => $flow['data']['time'], 'status' => 'confirmada',
        ]);
        $reply = $this->escribir('1');

        $this->assertStringContainsString('ya no se encuentra disponible', $reply);
        $this->assertDatabaseCount('appointments', 1);
        $this->assertSame('slot_taken', Cache::get('wa.bot.flow.573001234567')['step']);
    }

    public function test_reprogramar_desde_el_bot_rechaza_un_horario_que_ya_no_cabe(): void
    {
        $setting = SiteSetting::create(['data' => ['hours_wed' => '09:00 - 22:00']]);
        $cita = Appointment::create([
            'barber_id' => $this->deCita->id, 'service_id' => Service::firstOrFail()->id,
            'client_name' => 'Ana Gomez', 'client_phone' => '3001234567',
            'history_whatsapp_phone' => '573001234567', 'appointment_date' => now()->toDateString(),
            'appointment_time' => '21:30:00', 'status' => 'confirmada',
        ]);
        $this->escribir('hola');
        Cache::put('wa.bot.flow.573001234567', [
            'step' => 'mod_time',
            'data' => ['appointment_id' => $cita->id, 'date' => now()->toDateString(), 'slots' => ['21:30']],
            'history' => [],
        ], now()->addMinutes(30));

        $setting->update(['data' => array_merge($setting->data, ['hours_wed' => '09:00 - 18:00'])]);
        $reply = $this->escribir('1');

        $this->assertStringContainsString('disponibilidad cambió', $reply);
        $this->assertSame('mod_date', Cache::get('wa.bot.flow.573001234567')['step']);
        $this->assertSame('21:30', $cita->fresh()->startsAt()->format('H:i'));
    }

    public function test_cambiar_servicio_desde_el_bot_no_crea_un_solapamiento(): void
    {
        SiteSetting::create(['data' => ['hours_wed' => '09:00 - 20:00']]);
        $servicio = Service::firstOrFail();
        Service::create(['name' => 'Corte largo', 'price' => 30000, 'duration_minutes' => 60, 'active' => true]);
        $cita = Appointment::reserveSlot([
            'barber_id' => $this->deCita->id, 'service_id' => $servicio->id,
            'client_name' => 'Ana Gomez', 'client_phone' => '3001234567',
            'appointment_date' => now()->toDateString(), 'appointment_time' => '10:30', 'status' => 'confirmada',
        ]);
        Appointment::reserveSlot([
            'barber_id' => $this->deCita->id, 'service_id' => $servicio->id,
            'client_name' => 'Otro Cliente', 'appointment_date' => now()->toDateString(),
            'appointment_time' => '11:15', 'status' => 'confirmada',
        ]);
        $this->escribir('hola');
        Cache::put('wa.bot.flow.573001234567', [
            'step' => 'mod_service', 'data' => ['appointment_id' => $cita->id], 'history' => [],
        ], now()->addMinutes(30));

        $reply = $this->escribir('2'); // Corte largo

        $this->assertStringContainsString('ya está ocupado', $reply);
        $this->assertSame($servicio->id, $cita->fresh()->service_id);
        $this->assertDatabaseCount('appointments', 2);
    }

    public function test_cambiar_servicio_desde_el_bot_actualiza_el_precio_guardado(): void
    {
        SiteSetting::create(['data' => ['hours_wed' => '09:00 - 20:00']]);
        $service = Service::firstOrFail();
        $long = Service::create(['name' => 'Corte largo', 'price' => 30000, 'duration_minutes' => 60, 'active' => true]);
        $appointment = Appointment::reserveSlot([
            'barber_id' => $this->deCita->id, 'service_id' => $service->id,
            'service_price' => $service->price, 'client_name' => 'Ana Gomez', 'client_phone' => '3001234567',
            'appointment_date' => now()->toDateString(), 'appointment_time' => '10:30', 'status' => 'confirmada',
        ]);
        $this->escribir('hola');
        Cache::put('wa.bot.flow.573001234567', [
            'step' => 'mod_service', 'data' => ['appointment_id' => $appointment->id], 'history' => [],
        ], now()->addMinutes(30));

        $reply = $this->escribir('2');

        $this->assertStringContainsString('ahora es *Corte largo*', $reply);
        $this->assertSame($long->id, $appointment->fresh()->service_id);
        $this->assertEquals(30000, $appointment->fresh()->service_price);
    }

    public function test_cambiar_barbero_desde_el_bot_valida_sus_conflictos(): void
    {
        SiteSetting::create(['data' => ['hours_wed' => '09:00 - 20:00']]);
        $destino = User::factory()->create(['name' => 'Barbero Destino', 'role' => 'barbero', 'attention_mode' => 'citas', 'active' => true]);
        $servicio = Service::firstOrFail();
        $cita = Appointment::reserveSlot([
            'barber_id' => $this->deCita->id, 'service_id' => $servicio->id,
            'client_name' => 'Ana Gomez', 'client_phone' => '3001234567',
            'appointment_date' => now()->toDateString(), 'appointment_time' => '10:30', 'status' => 'confirmada',
        ]);
        Appointment::reserveSlot([
            'barber_id' => $destino->id, 'service_id' => $servicio->id,
            'client_name' => 'Otro Cliente', 'appointment_date' => now()->toDateString(),
            'appointment_time' => '10:30', 'status' => 'confirmada',
        ]);
        $this->escribir('hola');
        Cache::put('wa.bot.flow.573001234567', [
            'step' => 'mod_barber',
            'data' => ['appointment_id' => $cita->id, 'barbers' => [$destino->id]],
            'history' => [],
        ], now()->addMinutes(30));

        $reply = $this->escribir('1');

        $this->assertStringContainsString('ya tiene una cita', $reply);
        $this->assertSame($this->deCita->id, $cita->fresh()->barber_id);
        $this->assertDatabaseCount('appointments', 2);
    }

    public function test_ampliar_el_cierre_permite_confirmar_un_turno_despues_del_corte_anterior(): void
    {
        $setting = SiteSetting::create(['data' => ['hours_wed' => '09:00 - 20:00']]);
        $this->travelTo(Carbon::parse('2026-11-18 19:59:00'));
        $this->escribir('hola');
        $this->escribir('2');
        $this->escribir('Ana Gomez');
        $this->escribir('1');
        $this->escribir('1'); // confirmación abierta antes del corte

        $setting->update(['data' => array_merge($setting->data, ['hours_wed' => '09:00 - 22:00'])]);
        $this->travelTo(Carbon::parse('2026-11-18 20:01:00'));
        $this->escribir('1');

        $this->assertDatabaseCount('turns', 1);
    }

    public function test_tomar_turno_solo_muestra_barberos_de_turno_y_crea_un_turno(): void
    {
        $this->escribir('hola');
        $this->escribir('2');            // tomar turno
        $this->escribir('Ana Gomez');    // nombre
        $barberos = $this->escribir('1'); // servicio

        $this->assertStringContainsString('Carlos Turno', $barberos);
        $this->assertStringNotContainsString('Andres Cita', $barberos);

        $preview = $this->escribir('1'); // barbero
        $this->assertStringContainsString('Responde *SÍ* o *1*', $preview);
        $this->assertDatabaseCount('turns', 0);
        $this->assertDatabaseMissing('staff_notifications', ['type' => 'turn_new']);

        $this->escribir('1'); // confirmar
        $this->assertSame(1, Turn::where('barber_id', $this->deTurno->id)->count());
        $this->assertSame(0, Appointment::count());
    }

    public function test_turnos_de_la_web_y_whatsapp_comparten_cola_y_avisan_al_confirmar_y_al_llamar(): void
    {
        $this->post(route('public.booking.turn'), [
            'barber_id' => $this->deTurno->id,
            'service_id' => Service::firstOrFail()->id,
            'client_name' => 'Cliente de la web',
            'client_phone' => '310 123 4567',
            'payment_method' => 'efectivo',
        ])->assertRedirect(route('my-services.index'));

        $this->assertStringContainsString('tomar tu turno', $this->escribir(WhatsappBotService::TURN_REQUEST));
        $this->escribir('Ana Gomez');
        $this->escribir('1');
        $this->escribir('1');
        $this->assertDatabaseCount('turns', 1);
        $this->escribir('sí');

        $turn = Turn::where('client_name', 'Ana Gomez')->firstOrFail();
        $this->assertSame(2, $turn->turn_number);
        $this->assertSame('esperando', $turn->status);
        $this->assertDatabaseHas('staff_notifications', [
            'type' => 'turn_new',
            'title' => 'Nuevo turno #2 confirmado (WhatsApp): Ana Gomez',
            'url' => route('turns.index', [], false),
        ]);
        Http::assertSent(fn ($request) => str_contains((string) $request['text'], 'quedó registrado correctamente')
            && ! str_contains((string) $request['text'], 'http'));

        $this->escribir('sí'); // no duplica el turno ni el aviso al equipo
        $this->assertDatabaseCount('turns', 2);
        $this->assertSame(1, StaffNotification::where('type', 'turn_new')->where('title', 'like', '%(WhatsApp)%')->count());

        Turn::where('turn_number', 1)->firstOrFail()->update([
            'status' => 'atendiendo',
            'attendance_status' => 'presente',
            'attendance_verified_at' => now()->subMinutes(30),
            'started_at' => now()->subMinutes(30),
        ]);
        app(TurnQueueService::class)->advance($this->deTurno->id);

        $this->assertSame('llamado', $turn->fresh()->status);
        $this->assertDatabaseHas('client_notifications', [
            'notifiable_id' => $turn->id, 'type' => 'turn_called', 'channel' => 'whatsapp', 'status' => ClientNotification::SENT,
        ]);
        Http::assertSent(fn ($request) => $request['number'] === '573001234567'
            && str_contains((string) $request['text'], '¡Llegó tu turno!'));
    }

    public function test_el_bot_puede_consultar_en_el_mismo_numero_un_turno_hecho_en_la_web(): void
    {
        $this->post(route('public.booking.turn'), [
            'barber_id' => $this->deTurno->id,
            'service_id' => Service::firstOrFail()->id,
            'client_name' => 'Ana Gomez',
            'client_phone' => '300 123 4567',
            'payment_method' => 'efectivo',
        ])->assertRedirect(route('my-services.index'));

        $turn = Turn::firstOrFail();
        $reply = $this->escribir('mi turno');

        $this->assertStringContainsString('Estado: *Llamado*', $reply);
        $this->assertStringContainsString(ClientServiceAccess::recoveryUrl($turn), $reply);
        $this->assertDatabaseCount('turns', 1);
    }

    public function test_la_web_abre_whatsapp_con_los_comandos_para_turno_y_asesor(): void
    {
        SiteSetting::create(['data' => ['whatsapp' => '573006789012']]);
        $url = 'https://wa.me/573006789012?text=';
        $advisor = $url.rawurlencode(WhatsappBotService::ADVISOR_REQUEST);

        $this->get(route('public.booking', ['tipo' => 'turno']))->assertOk()
            ->assertSee($url.rawurlencode(WhatsappBotService::TURN_REQUEST))
            ->assertSee($advisor);
        $this->get(route('public.contact'))->assertOk()->assertSee($advisor);
    }

    public function test_turno_con_barbero_libre_recibe_confirmacion_antes_del_llamado(): void
    {
        // Barbero libre: al tomar el turno la fila lo llama de inmediato ("¡Llegó tu turno!").
        $this->escribir('hola');
        $this->escribir('2');
        $this->escribir('Ana Gomez');
        $this->escribir('1');
        $this->escribir('1');
        $before = count(Http::recorded());
        $this->escribir('1');

        $this->assertSame('llamado', Turn::firstOrFail()->status);
        $messages = Http::recorded()->slice($before)->map(fn ($pair) => (string) $pair[0]['text'])->values();
        $this->assertStringContainsString('👤 Cliente: *Ana Gomez*', $messages[0]);
        $this->assertStringNotContainsString('http', $messages[0]);
        $this->assertStringContainsString('¡Llegó tu turno!', $messages[1]);
    }

    public function test_turno_se_puede_confirmar_en_la_hora_exacta_de_cierre(): void
    {
        $this->travelTo(Carbon::parse('2026-11-18 19:59:00'));
        $this->escribir('hola');
        $this->escribir('2');
        $this->escribir('Ana Gomez');
        $this->escribir('1');
        $this->escribir('1');

        $this->travelTo(Carbon::parse('2026-11-18 20:00:00'));
        $this->escribir('sí');

        $this->assertDatabaseCount('turns', 1);
        $this->assertSame('llamado', Turn::firstOrFail()->status);
    }

    public function test_turno_no_se_guarda_si_el_cierre_ocurre_antes_de_confirmar(): void
    {
        $this->travelTo(Carbon::parse('2026-11-18 19:59:00'));
        $this->escribir('hola');
        $this->escribir('2');
        $this->escribir('Ana Gomez');
        $this->escribir('1');
        $this->escribir('1');

        $this->travelTo(Carbon::parse('2026-11-18 20:00:01'));
        $this->assertStringContainsString('se reciben hasta las 8:00 p. m.', $this->escribir('sí'));
        $this->assertDatabaseCount('turns', 0);
    }

    public function test_cancelar_busca_la_reserva_por_nombre_aunque_se_hiciera_con_otro_telefono(): void
    {
        // Reservada en la página con OTRO teléfono: por número no se encontraría.
        $cita = Appointment::create([
            'barber_id' => $this->deCita->id, 'client_name' => 'María José Gómez', 'client_phone' => '310 555 4321',
            'appointment_date' => now()->addDay()->toDateString(), 'appointment_time' => '15:00:00', 'status' => 'confirmada',
        ]);

        $this->escribir('hola');
        $pide = $this->escribir('7'); // cancelar una reserva
        $this->assertStringContainsString('1. 📅 Mi cita', $pide);

        $this->assertStringContainsString('nombre y apellido', $this->escribir('1'));

        // Nombre sin tildes ni mayúsculas: igual la encuentra, pero como el teléfono no es el de este
        // WhatsApp, pide los 4 últimos dígitos del teléfono de la reserva.
        $this->assertStringContainsString('4 últimos dígitos', $this->escribir('maria gomez'));
        $this->assertStringContainsString('no coinciden', $this->escribir('9999'));
        $this->assertStringContainsString('Confirmas que deseas cancelar', $this->escribir('4321'));

        $this->escribir('1');
        $this->assertSame('cancelada', $cita->fresh()->status);
    }

    public function test_whatsapp_no_puede_cancelar_ni_modificar_una_cita_con_llegada_verificada(): void
    {
        $service = Service::firstOrFail();
        $cita = Appointment::create([
            'barber_id' => $this->deCita->id, 'service_id' => $service->id,
            'client_name' => 'Ana Verificada', 'client_phone' => '3001234567',
            'appointment_date' => now()->toDateString(), 'appointment_time' => '10:00:00',
            'status' => 'confirmada', 'attendance_status' => 'presente',
            'attendance_verified_at' => now(), 'started_at' => now(),
        ]);

        $this->escribir('cancelar');
        $this->assertStringContainsString('No encontré', $this->escribir('Ana Verificada'));
        $this->assertSame('confirmada', $cita->fresh()->status);
        $this->assertSame('presente', $cita->fresh()->attendance_status);
    }

    public function test_whatsapp_no_puede_modificar_una_cita_con_llegada_verificada(): void
    {
        $service = Service::firstOrFail();
        $cita = Appointment::create([
            'barber_id' => $this->deCita->id, 'service_id' => $service->id,
            'client_name' => 'Ana Verificada', 'client_phone' => '3001234567',
            'appointment_date' => now()->toDateString(), 'appointment_time' => '10:00:00',
            'status' => 'confirmada', 'attendance_status' => 'presente',
            'attendance_verified_at' => now(), 'started_at' => now(),
        ]);

        $this->escribir('hola');
        $this->assertStringContainsString('no encontramos', $this->escribir('6'));
        $cita->refresh();
        $this->assertSame('confirmada', $cita->status);
        $this->assertSame('presente', $cita->attendance_status);
        $this->assertSame($service->id, $cita->service_id);
    }

    public function test_cancelar_con_varias_reservas_deja_elegir_cual(): void
    {
        $turno = app(\App\Services\TurnService::class)->createFor($this->deTurno, [
            'client_name' => 'Pedro Pérez', 'client_phone' => '3001234567',
        ]);
        $cita = Appointment::create([
            'barber_id' => $this->deCita->id, 'client_name' => 'Pedro Perez', 'client_phone' => '3001234567',
            'appointment_date' => now()->addDays(2)->toDateString(), 'appointment_time' => '11:00:00', 'status' => 'confirmada',
        ]);

        $this->escribir('cancelar');
        $lista = $this->escribir('Pedro Pérez');
        $this->assertStringContainsString('varias reservas', $lista);
        $this->assertStringContainsString('Turno', $lista);
        $this->assertStringContainsString('Cita', $lista);

        // Mismo teléfono que este WhatsApp: no pide dígitos, va directo a confirmar.
        $this->assertStringContainsString('Confirmas que deseas cancelar', $this->escribir('1'));
        $this->escribir('1');

        $this->assertSame('cancelado', $turno->fresh()->status);
        $this->assertSame('confirmada', $cita->fresh()->status);
    }

    public function test_las_reservas_de_dias_anteriores_no_se_pueden_cancelar(): void
    {
        Appointment::create([
            'barber_id' => $this->deCita->id, 'client_name' => 'Rosa Díaz', 'client_phone' => '3001234567',
            'appointment_date' => now()->subDay()->toDateString(), 'appointment_time' => '15:00:00', 'status' => 'confirmada',
        ]);
        Turn::create([
            'barber_id' => $this->deTurno->id, 'client_name' => 'Rosa Díaz', 'client_phone' => '3001234567',
            'turn_date' => now()->subDay()->toDateString(), 'turn_number' => 1, 'status' => 'esperando',
        ]);

        $this->escribir('cancelar');
        $this->assertStringContainsString('No encontré', $this->escribir('Rosa Diaz'));
    }

    public function test_cancelar_avisa_si_no_hay_reservas_a_ese_nombre(): void
    {
        $this->escribir('cancelar');
        $this->assertStringContainsString('No encontré', $this->escribir('Nadie Existe'));
    }

    public function test_el_modulo_de_turnos_no_muestra_citas_ni_deja_crearlas(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        Appointment::create([
            'barber_id' => $this->deCita->id, 'client_name' => 'Cliente De Cita', 'client_phone' => '3000000000',
            'appointment_date' => now()->toDateString(), 'appointment_time' => '11:00:00', 'status' => 'confirmada',
        ]);

        $page = $this->actingAs($admin)->get(route('turns.index'))->assertOk();
        $page->assertDontSee('Cliente De Cita');
        $page->assertDontSee('Andres Cita'); // el barbero de citas no aparece para dar turnos
        $page->assertSee('Carlos Turno');

        // Un turno con un barbero de citas se rechaza.
        $this->actingAs($admin)->post(route('turns.store'), [
            'barber_id' => $this->deCita->id, 'client_name' => 'Luis',
        ])->assertSessionHasErrors('barber_id');

        $this->actingAs($admin)->post(route('turns.store'), [
            'barber_id' => $this->deTurno->id, 'client_name' => 'Luis',
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, Turn::count());
        $this->assertSame(1, Appointment::count()); // no se creó ninguna cita desde Turnos
    }
}
