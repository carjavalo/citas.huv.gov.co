<?php

namespace Tests\Feature;

use App\Models\solicitudes;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * solicitudes:limpiar-documentos-antiguos: borra del disco los documentos de solicitudes
 * rechazadas o eliminadas hasta 2025-12-31 sin tocar los de ninguna solicitud que se conserva.
 *
 * Usa la base de datos configurada (cada prueba se deshace) y un disco "upload" simulado.
 */
class LimpiezaDocumentosAntiguosTest extends TestCase
{
    use DatabaseTransactions;

    private const VIEJO = '2025-06-10 10:00:00';
    private const NUEVO = '2026-02-10 10:00:00';

    private $informesAntes = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('upload');
        $this->informesAntes = glob(storage_path('app/limpieza-documentos/*.csv')) ?: [];
    }

    protected function tearDown(): void
    {
        foreach (array_diff(glob(storage_path('app/limpieza-documentos/*.csv')) ?: [], $this->informesAntes) as $informe) {
            @unlink($informe);
        }
        parent::tearDown();
    }

    private function paciente(): User
    {
        return User::forceCreate([
            'name' => 'Prueba', 'apellido1' => 'Limpieza', 'tdocumento' => 1,
            'ndocumento' => (string) random_int(9100000000, 9199999999), 'telefono1' => '3000000000',
            'eps' => 1, 'email' => 'prueba.limpieza.' . uniqid() . '@example.test',
            'password' => bcrypt('x'), 'email_verified_at' => now(),
        ]);
    }

    /** Crea el archivo en el disco simulado con la fecha de modificación indicada. */
    private function archivo(string $ruta, string $modificado = self::VIEJO): string
    {
        Storage::disk('upload')->put($ruta, '%PDF-1.4 ' . $ruta);
        touch(Storage::disk('upload')->path($ruta), strtotime($modificado));

        return $ruta;
    }

    private function solicitud(User $paciente, string $estado, string $creada, array $rutas): solicitudes
    {
        return solicitudes::forceCreate($rutas + [
            'pacid' => $paciente->id, 'espec' => '99', 'estado' => $estado, 'solnum' => 1,
            'pachis' => 'pendiente', 'pacordmed' => 'pendiente', 'pacdocid' => 'pendiente',
            'created_at' => $creada, 'updated_at' => $creada,
        ]);
    }

    private function existe(string $ruta): bool
    {
        return Storage::disk('upload')->exists($ruta);
    }

    private function limpiar(): void
    {
        $this->artisan('solicitudes:limpiar-documentos-antiguos', ['--ejecutar' => true, '--forzar' => true])
            ->assertExitCode(0);
    }

    /** @test */
    public function borra_los_documentos_de_una_rechazada_antigua_y_su_carpeta_vacia()
    {
        $p = $this->paciente();
        $c = "Documentos/usuario{$p->id}/solicitud_1";
        $this->solicitud($p, 'Rechazada', self::VIEJO, [
            'pachis' => $this->archivo("$c/historia.pdf"),
            'pacordmed' => $this->archivo("$c/orden.pdf"),
            'pacdocid' => $this->archivo("$c/cedula.pdf"),
        ]);

        $this->limpiar();

        $this->assertFalse($this->existe("$c/historia.pdf"));
        $this->assertFalse($this->existe("$c/orden.pdf"));
        $this->assertFalse($this->existe("$c/cedula.pdf"));
        $this->assertDirectoryDoesNotExist(Storage::disk('upload')->path($c));
    }

    /** @test */
    public function un_archivo_compartido_con_una_solicitud_actual_no_se_borra()
    {
        // Antes de 2026 la carpeta se numeraba contando carpetas: una solicitud nueva podía
        // caer en la carpeta (y el mismo nombre de archivo) de una rechazada vieja.
        $p = $this->paciente();
        $c = "Documentos/usuario{$p->id}/solicitud_2";
        $compartido = $this->archivo("$c/cedula.pdf");
        $soloRechazada = $this->archivo("$c/historia vieja.pdf");
        $soloActual = $this->archivo("$c/HC_historia nueva.pdf", self::NUEVO);

        $this->solicitud($p, 'Rechazada', self::VIEJO, ['pachis' => $soloRechazada, 'pacdocid' => $compartido]);
        $actual = $this->solicitud($p, 'Pendiente', self::NUEVO, ['pachis' => $soloActual, 'pacdocid' => $compartido]);

        $this->limpiar();

        $this->assertFalse($this->existe($soloRechazada));
        $this->assertTrue($this->existe($compartido));
        $this->assertTrue($this->existe($soloActual));
        $this->assertSame($compartido, $actual->fresh()->pacdocid); // la base de datos no cambia
    }

    /** @test */
    public function la_proteccion_no_distingue_mayusculas_ni_codificacion_url()
    {
        $p = $this->paciente();
        $c = "Documentos/usuario{$p->id}/solicitud_3";
        $archivo = $this->archivo("$c/Cédula Peña.pdf");

        $this->solicitud($p, 'Rechazada', self::VIEJO, ['pacdocid' => $archivo]);
        $this->solicitud($p, 'Agendado', self::VIEJO, ['pacdocid' => "documentos/usuario{$p->id}/solicitud_3/" . rawurlencode('cédula peña.pdf')]);

        $this->limpiar();

        $this->assertTrue($this->existe($archivo));
    }

    /** @test */
    public function no_toca_rechazadas_de_2026_ni_solicitudes_antiguas_de_otros_estados()
    {
        $p = $this->paciente();
        $rechazada2026 = $this->archivo("Documentos/usuario{$p->id}/solicitud_4/h.pdf");
        $agendada2025 = $this->archivo("Documentos/usuario{$p->id}/solicitud_5/h.pdf");
        $pendiente2025 = $this->archivo("Documentos/usuario{$p->id}/solicitud_6/h.pdf");
        $this->solicitud($p, 'Rechazada', self::NUEVO, ['pachis' => $rechazada2026]);
        $this->solicitud($p, 'Agendado', self::VIEJO, ['pachis' => $agendada2025, 'certfdo_cita' => $this->archivo("Documentos/usuario{$p->id}/solicitud_5/cita.pdf")]);
        $this->solicitud($p, 'Pendiente', self::VIEJO, ['pachis' => $pendiente2025]);

        $this->limpiar();

        $this->assertTrue($this->existe($rechazada2026));
        $this->assertTrue($this->existe($agendada2025));
        $this->assertTrue($this->existe("Documentos/usuario{$p->id}/solicitud_5/cita.pdf"));
        $this->assertTrue($this->existe($pendiente2025));
    }

    /** @test */
    public function un_documento_de_una_rechazada_modificado_despues_de_la_fecha_no_se_borra()
    {
        $p = $this->paciente();
        $archivo = $this->archivo("Documentos/usuario{$p->id}/solicitud_7/h.pdf", self::NUEVO);
        $this->solicitud($p, 'Rechazado', self::VIEJO, ['pachis' => $archivo]);

        $this->limpiar();

        $this->assertTrue($this->existe($archivo));
    }

    /** @test */
    public function borra_las_carpetas_de_solicitudes_eliminadas_que_nadie_usa()
    {
        $p = $this->paciente();
        // Solicitud eliminada: su carpeta quedó en el disco y ya no está en la base de datos
        $eliminada = $this->archivo("Documentos/usuario{$p->id}/solicitud_8/historia.pdf");
        // Carpeta sin solicitudes pero con un archivo de 2026: se conserva ese archivo
        $reciente = $this->archivo("Documentos/usuario{$p->id}/solicitud_9/nuevo.pdf", self::NUEVO);
        // Archivo sin registrar dentro de la carpeta de una solicitud que existe (p. ej. un
        // adjunto extra del consultor): la carpeta está en uso y no se toca
        $c = "Documentos/usuario{$p->id}/solicitud_10";
        $this->solicitud($p, 'Agendado', self::VIEJO, ['pachis' => $this->archivo("$c/historia.pdf")]);
        $extra = $this->archivo("$c/preparacion.pdf");

        $this->limpiar();

        $this->assertFalse($this->existe($eliminada));
        $this->assertDirectoryDoesNotExist(Storage::disk('upload')->path("Documentos/usuario{$p->id}/solicitud_8"));
        $this->assertTrue($this->existe($reciente));
        $this->assertTrue($this->existe($extra));
        $this->assertTrue($this->existe("$c/historia.pdf"));
    }

    /** @test */
    public function no_toca_carpetas_que_aparecen_en_correos_en_cola()
    {
        $p = $this->paciente();
        $archivo = $this->archivo("Documentos/usuario{$p->id}/solicitud_11/cita.pdf");
        DB::table('jobs')->insert([
            'queue' => 'default', 'attempts' => 0, 'reserved_at' => null,
            'available_at' => time(), 'created_at' => time(),
            'payload' => json_encode(['data' => ['command' => 's:60:"C:\\xampp\\htdocs\\citas\\public\\Documentos\\usuario' . $p->id . '\\solicitud_11\\cita.pdf";']]),
        ]);

        $this->limpiar();

        $this->assertTrue($this->existe($archivo));
    }

    /** @test */
    public function la_simulacion_no_borra_nada_y_no_toca_rutas_de_s3()
    {
        $p = $this->paciente();
        $archivo = $this->archivo("Documentos/usuario{$p->id}/solicitud_12/h.pdf");
        $this->solicitud($p, 'Rechazada', self::VIEJO, ['pachis' => $archivo, 'pacdocid' => 's3:solicitudes/1/solicitud_1/DI_x.pdf']);
        $eliminada = $this->archivo("Documentos/usuario{$p->id}/solicitud_13/h.pdf");

        $this->artisan('solicitudes:limpiar-documentos-antiguos')
            ->expectsOutput('Simulación: no se borró nada. Para borrar, agregue --ejecutar.')
            ->assertExitCode(0);

        $this->assertTrue($this->existe($archivo));
        $this->assertTrue($this->existe($eliminada));
    }

    /** @test */
    public function sin_confirmar_no_borra_y_rechaza_fechas_invalidas()
    {
        $p = $this->paciente();
        $archivo = $this->archivo("Documentos/usuario{$p->id}/solicitud_14/h.pdf");
        $this->solicitud($p, 'Rechazada', self::VIEJO, ['pachis' => $archivo]);

        $this->artisan('solicitudes:limpiar-documentos-antiguos', ['--ejecutar' => true])
            ->expectsConfirmation('¿Borrar 1 archivos (0,0 MB)? No se puede deshacer.', 'no')
            ->expectsOutput('Cancelado: no se borró nada.');
        $this->assertTrue($this->existe($archivo));

        $this->artisan('solicitudes:limpiar-documentos-antiguos', ['--hasta' => '31/12/2025'])->assertExitCode(1);
        $this->artisan('solicitudes:limpiar-documentos-antiguos', ['--hasta' => now()->toDateString()])->assertExitCode(1);
    }
}
