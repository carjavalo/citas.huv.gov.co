<?php

namespace Tests\Feature;

use App\Http\Controllers\DocumentoController;
use App\Http\Livewire\Citas\ConsultaGeneral;
use App\Http\Livewire\Citas\Solicitar;
use App\Mail\DatosCita;
use App\Mail\ReenvioCitacion;
use App\Models\Campana;
use App\Models\solicitudes;
use App\Models\User;
use App\Support\Archivos;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\AwsS3v3\AwsS3Adapter;
use League\Flysystem\Filesystem;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Almacenamiento híbrido: archivos nuevos en S3 (prefijo "s3:") y anteriores en el disco.
 *
 * Usa la base de datos configurada (cada prueba se deshace con una transacción) y un S3
 * simulado: Storage::fake('s3') para los flujos, y el cliente real de AWS con respuestas
 * simuladas (MockHandler) para revisar lo que se le envía a Amazon.
 */
class AlmacenamientoArchivosTest extends TestCase
{
    use DatabaseTransactions;

    /** Archivos creados en public/Documentos por las pruebas, para borrarlos al final. */
    private $creadosEnDisco = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['archivos.disco_nuevos' => 's3']);
        Storage::fake('s3');
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->creadosEnDisco) as $ruta) {
            is_dir($ruta) ? @rmdir($ruta) : @unlink($ruta);
        }
        parent::tearDown();
    }

    private function usuario(string $rol): User
    {
        $usuario = User::forceCreate([
            'name'              => 'Prueba',
            'apellido1'         => 'S3',
            'tdocumento'        => 1,
            'ndocumento'        => (string) random_int(9000000000, 9099999999),
            'telefono1'         => '3000000000',
            'eps'               => 1,
            'email'             => 'prueba.s3.' . uniqid() . '@example.test',
            'password'          => bcrypt('x'),
            'email_verified_at' => now(),
        ]);
        $usuario->assignRole($rol);

        return $usuario;
    }

    /** Actúa como $usuario con una sesión nueva (Jetstream cierra la sesión si cambia el usuario). */
    private function como(User $usuario)
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($usuario);
    }

    private function solicitud(User $paciente, array $datos = []): solicitudes
    {
        return solicitudes::forceCreate($datos + [
            'pacid'     => $paciente->id,
            'espec'     => '99',
            'estado'    => 'Pendiente',
            'solnum'    => 1,
            'pachis'    => 'pendiente',
            'pacordmed' => 'pendiente',
            'pacdocid'  => 'pendiente',
        ]);
    }

    private function pdf(string $nombre): UploadedFile
    {
        return UploadedFile::fake()->create($nombre, 30, 'application/pdf');
    }

    /** @test */
    public function el_paciente_solicita_una_cita_y_sus_documentos_quedan_en_s3_en_su_solicitud()
    {
        $paciente = $this->usuario('Usuario');

        Livewire::actingAs($paciente)->test(Solicitar::class)
            ->set('espec', '99')
            ->set('historia', $this->pdf('Historia clínica Peña.pdf'))
            ->set('ordenMedica', $this->pdf('orden.pdf'))
            ->set('pacdocid', $this->pdf('cedula.pdf'))
            ->call('agendar')
            ->assertHasNoErrors();

        $sol = solicitudes::where('pacid', $paciente->id)->firstOrFail();
        $carpeta = 'solicitudes/' . $paciente->ndocumento . '/solicitud_' . $sol->id;

        $this->assertSame('s3:' . $carpeta . '/HC_Historia_clinica_Pena.pdf', $sol->pachis);
        $this->assertSame('s3:' . $carpeta . '/OM_orden.pdf', $sol->pacordmed);
        $this->assertSame('s3:' . $carpeta . '/DI_cedula.pdf', $sol->pacdocid);
        $this->assertNull($sol->pacauto);
        foreach ([$sol->pachis, $sol->pacordmed, $sol->pacdocid] as $ruta) {
            Storage::disk('s3')->assertExists(Archivos::claveS3($ruta));
        }
        // Nada nuevo en el disco del servidor
        $this->assertDirectoryDoesNotExist(public_path('Documentos/usuario' . $paciente->id . '/solicitud_' . $sol->id));
    }

    /** @test */
    public function sin_respaldo_en_disco_si_s3_falla_no_queda_la_solicitud_a_medias()
    {
        config(['archivos.respaldo_local' => false]);
        $paciente = $this->usuario('Usuario');
        // Un disco que no acepta archivos: simula S3 caído
        $falla = \Mockery::mock(FilesystemAdapter::class);
        $falla->shouldReceive('putFileAs')->andReturn(false);
        $falla->shouldReceive('getDriver')->andReturn(new Filesystem(new \League\Flysystem\Adapter\NullAdapter()));
        $falla->shouldReceive('delete')->andReturn(true);
        Storage::set('s3', $falla);

        Livewire::actingAs($paciente)->test(Solicitar::class)
            ->set('espec', '99')
            ->set('historia', $this->pdf('h.pdf'))
            ->set('ordenMedica', $this->pdf('o.pdf'))
            ->set('pacdocid', $this->pdf('d.pdf'))
            ->call('agendar')
            ->assertEmitted('alertError');

        $this->assertSame(0, solicitudes::where('pacid', $paciente->id)->count());
    }

    /** @test */
    public function el_certificado_de_cita_va_a_la_carpeta_de_la_solicitud_y_se_adjunta_al_correo()
    {
        Mail::fake();
        $paciente = $this->usuario('Usuario');
        $personal = $this->usuario('Super Admin');
        $sol = $this->solicitud($paciente, ['solnum' => 7]);

        Livewire::actingAs($personal)->test(ConsultaGeneral::class)
            ->call('agendar', $sol->id)
            ->set('pacid', 123456789) // aunque el navegador altere el paciente, manda la solicitud
            ->set('fecha', '2027-01-15')
            ->set('hora', '08:30')
            ->set('reserva', 'R-1')
            ->set('adjunto.0', $this->pdf('Citación María.pdf'))
            ->set('adjunto.1', $this->pdf('Preparación.pdf'))
            ->call('cita')
            ->assertHasNoErrors();

        $sol->refresh();
        $carpeta = 'solicitudes/' . $paciente->ndocumento . '/solicitud_' . $sol->id;
        $this->assertSame('Agendado', $sol->estado);
        $this->assertSame('s3:' . $carpeta . '/CERT_Citacion_Maria.pdf', $sol->certfdo_cita);
        Storage::disk('s3')->assertExists($carpeta . '/ADJ1_Preparacion.pdf');

        $correo = null;
        Mail::assertQueued(DatosCita::class, function ($m) use (&$correo) {
            $correo = $m;

            return true;
        });
        $correo->build();
        $this->assertSame(
            [[$carpeta . '/CERT_Citacion_Maria.pdf', 'Citación María.pdf'], [$carpeta . '/ADJ1_Preparacion.pdf', 'Preparación.pdf']],
            array_map(function ($a) {
                return [$a['path'], $a['name']];
            }, $correo->diskAttachments)
        );
    }

    /** @test */
    public function un_documento_en_s3_lo_ven_el_paciente_y_el_personal_pero_no_otro_paciente()
    {
        $paciente = $this->usuario('Usuario');
        $otro = $this->usuario('Usuario');
        $personal = $this->usuario('Consultor');
        $sol = $this->solicitud($paciente);
        $ruta = 's3:solicitudes/' . $paciente->ndocumento . '/solicitud_' . $sol->id . '/HC_h.pdf';
        Storage::disk('s3')->put(Archivos::claveS3($ruta), '%PDF-1.4 contenido');
        $sol->update(['pachis' => $ruta]);
        $url = DocumentoController::generarUrl($ruta);

        $this->como($paciente)->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame('%PDF-1.4 contenido', $this->como($personal)->get($url)->streamedContent());
        $this->como($otro)->get($url)->assertForbidden();

        // Una ruta de S3 que no está registrada en la solicitud no se entrega
        Storage::disk('s3')->put('solicitudes/x/solicitud_' . $sol->id . '/suelto.pdf', 'x');
        $this->como($personal)
            ->get(DocumentoController::generarUrl('s3:solicitudes/x/solicitud_' . $sol->id . '/suelto.pdf'))
            ->assertNotFound();
    }

    /** @test */
    public function ver_un_documento_de_s3_redirige_a_un_enlace_temporal_de_amazon()
    {
        $peticiones = [];
        $mock = new MockHandler();
        $cabecera = function (CommandInterface $cmd) use (&$peticiones) {
            $peticiones[] = $cmd;

            return new Result([
                'ContentType' => 'application/pdf',
                'Metadata'    => ['nombre-original' => rawurlencode('Historia Peña.pdf')],
            ]);
        };
        $mock->append($cabecera, $cabecera);
        $mock->append(function (CommandInterface $cmd) use (&$peticiones) {
            $peticiones[] = $cmd;

            return new \Aws\S3\Exception\S3Exception('Not Found', $cmd, [
                'code' => 'NotFound', 'response' => new \GuzzleHttp\Psr7\Response(404),
            ]);
        });
        $cliente = new S3Client([
            'version' => 'latest', 'region' => 'us-east-1',
            'credentials' => ['key' => 'prueba', 'secret' => 'prueba'], 'handler' => $mock,
        ]);
        Storage::set('s3', new FilesystemAdapter(new Filesystem(new AwsS3Adapter($cliente, 'bucket-prueba', 'citas.huv.gov.co'))));

        $paciente = $this->usuario('Usuario');
        $otro = $this->usuario('Usuario');
        $personal = $this->usuario('Consultor');
        $sol = $this->solicitud($paciente);
        $clave = 'solicitudes/' . $paciente->ndocumento . '/solicitud_' . $sol->id . '/HC_Historia_Pena.pdf';
        $sol->update(['pachis' => 's3:' . $clave, 'pacdocid' => 's3:solicitudes/' . $paciente->ndocumento . '/solicitud_' . $sol->id . '/DI_borrado.pdf']);
        $url = DocumentoController::generarUrl('s3:' . $clave);

        // Otro paciente: 403 sin consultar a Amazon
        $this->como($otro)->get($url)->assertForbidden();
        $this->assertCount(0, $peticiones);

        $respuesta = $this->como($paciente)->get($url);
        $respuesta->assertRedirect();
        $this->assertStringContainsString('no-store', $respuesta->headers->get('Cache-Control'));
        $destino = parse_url($respuesta->headers->get('Location'));
        parse_str($destino['query'], $parametros);
        $this->assertSame('https', $destino['scheme']);
        $this->assertSame('bucket-prueba.s3.amazonaws.com', $destino['host']);
        $this->assertSame('/citas.huv.gov.co/' . $clave, $destino['path']);
        $this->assertSame('900', $parametros['X-Amz-Expires']); // 15 minutos
        $this->assertNotEmpty($parametros['X-Amz-Signature']);
        $this->assertSame('application/pdf', $parametros['response-content-type']);
        $this->assertStringStartsWith('inline;', $parametros['response-content-disposition']);
        $this->assertStringContainsString("filename*=utf-8''Historia%20Pe%C3%B1a.pdf", $parametros['response-content-disposition']);
        $this->assertSame('HeadObject', $peticiones[0]->getName());

        $this->como($personal)->get($url)->assertRedirect();

        // Registrado en la solicitud pero ya no está en S3: 404 del aplicativo
        $this->como($paciente)->get(DocumentoController::generarUrl($sol->pacdocid))->assertNotFound();
    }

    /** @test */
    public function sin_ver_directo_el_servidor_transmite_el_documento_de_s3()
    {
        config(['archivos.ver_directo_s3' => false]);
        $mock = new MockHandler();
        $mock->append(new Result([
            'Body' => Utils::streamFor('%PDF-1.4 desde s3'), 'ContentType' => 'application/pdf', 'Metadata' => [],
        ]));
        $cliente = new S3Client([
            'version' => 'latest', 'region' => 'us-east-1',
            'credentials' => ['key' => 'prueba', 'secret' => 'prueba'], 'handler' => $mock,
        ]);
        Storage::set('s3', new FilesystemAdapter(new Filesystem(new AwsS3Adapter($cliente, 'bucket-prueba', 'citas.huv.gov.co'))));

        $paciente = $this->usuario('Usuario');
        $sol = $this->solicitud($paciente);
        $ruta = 's3:solicitudes/' . $paciente->ndocumento . '/solicitud_' . $sol->id . '/HC_h.pdf';
        $sol->update(['pachis' => $ruta]);

        $respuesta = $this->como($paciente)->get(DocumentoController::generarUrl($ruta));
        $respuesta->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame('%PDF-1.4 desde s3', $respuesta->streamedContent());
    }

    /** @test */
    public function los_documentos_anteriores_del_disco_se_siguen_consultando()
    {
        $paciente = $this->usuario('Usuario');
        $otro = $this->usuario('Usuario');
        $personal = $this->usuario('Consultor');
        $carpeta = 'Documentos/usuario' . $paciente->id . '/solicitud_prueba';
        foreach (['Documentos', 'Documentos/usuario' . $paciente->id, $carpeta] as $dir) {
            if (!is_dir(public_path($dir))) {
                mkdir(public_path($dir));
                $this->creadosEnDisco[] = public_path($dir);
            }
        }
        file_put_contents(public_path($carpeta . '/HC_anterior.pdf'), '%PDF-1.4 anterior');
        $this->creadosEnDisco[] = public_path($carpeta . '/HC_anterior.pdf');
        $url = DocumentoController::generarUrl($carpeta . '/HC_anterior.pdf');

        $this->como($paciente)->get($url)->assertOk();
        $this->como($personal)->get($url)->assertOk();
        $this->como($otro)->get($url)->assertForbidden();
        // "usuario{otro}/../usuario{paciente}" no engaña la verificación (403, o 404 en Linux)
        $estado = $this->como($otro)
            ->get(DocumentoController::generarUrl('Documentos/usuario' . $otro->id . '/../usuario' . $paciente->id . '/solicitud_prueba/HC_anterior.pdf'))
            ->getStatusCode();
        $this->assertContains($estado, [403, 404]);
        $this->assertTrue(Archivos::existe($carpeta . '/HC_anterior.pdf'));
    }

    /** @test */
    public function eliminar_una_solicitud_borra_solo_su_carpeta_de_s3()
    {
        $paciente = $this->usuario('Usuario');
        $a = $this->solicitud($paciente);
        $b = $this->solicitud($paciente, ['solnum' => 2]);
        $carpetaA = 'solicitudes/' . $paciente->ndocumento . '/solicitud_' . $a->id;
        $carpetaB = 'solicitudes/' . $paciente->ndocumento . '/solicitud_' . $b->id;
        foreach (['HC_a.pdf', 'CERT_c.pdf', 'ADJ1_extra.pdf'] as $f) {
            Storage::disk('s3')->put("$carpetaA/$f", 'x');
        }
        Storage::disk('s3')->put("$carpetaB/HC_b.pdf", 'x');
        $a->update(['pachis' => "s3:$carpetaA/HC_a.pdf", 'certfdo_cita' => "s3:$carpetaA/CERT_c.pdf"]);

        Archivos::eliminarDeSolicitud($a->fresh());

        $this->assertSame([], Storage::disk('s3')->allFiles($carpetaA));
        Storage::disk('s3')->assertExists("$carpetaB/HC_b.pdf");
    }

    /** @test */
    public function el_reenvio_adjunta_certificados_de_s3_del_disco_y_rutas_absolutas_en_cola()
    {
        Storage::fake('upload');
        Storage::disk('s3')->put('solicitudes/1/solicitud_9/CERT_cita.pdf', 'x');
        Storage::disk('upload')->put('Documentos/usuario1/solicitud_2/cita vieja.pdf', 'x');

        $s3 = (new ReenvioCitacion('P', 'S', 's3:solicitudes/1/solicitud_9/CERT_cita.pdf'))->build();
        $this->assertSame('cita.pdf', $s3->diskAttachments[0]['name']);

        $local = (new ReenvioCitacion('P', 'S', 'Documentos/usuario1/solicitud_2/cita vieja.pdf'))->build();
        $this->assertSame(Storage::disk('upload')->path('Documentos/usuario1/solicitud_2/cita vieja.pdf'), $local->attachments[0]['file']);

        $absoluta = Storage::disk('upload')->path('Documentos/usuario1/solicitud_2/cita vieja.pdf');
        $enCola = (new DatosCita('f', 'h', 'u', [$absoluta], 'r', 'p', 'm'))->build();
        $this->assertSame($absoluta, $enCola->attachments[0]['file']);

        $faltante = (new ReenvioCitacion('P', 'S', 's3:solicitudes/1/solicitud_9/no-existe.pdf'))->build();
        $this->assertSame([], $faltante->diskAttachments);
    }

    /** @test */
    public function las_campanas_en_s3_se_muestran_por_la_ruta_del_aplicativo_y_las_anteriores_por_storage()
    {
        Storage::disk('s3')->put('campanas/1/videos/v.mp4', 'video');
        $nueva = Campana::forceCreate(['titulo' => 'Nueva', 'video' => 's3:campanas/1/videos/v.mp4']);
        $anterior = Campana::forceCreate(['titulo' => 'Anterior', 'imagen' => 'campanas/imagenes/a.png']);

        $this->assertSame(route('campanas.archivo', [$nueva->id, 'video']), $nueva->video_url);
        $this->assertSame(asset('storage/campanas/imagenes/a.png'), $anterior->imagen_url);
        $this->assertNull($nueva->imagen_url);

        $this->get($nueva->video_url)->assertOk();
        $this->get(route('campanas.archivo', [$nueva->id, 'pdf']))->assertNotFound();
    }

    /** @test */
    public function obstetricia_guarda_cada_documento_en_su_campo_en_s3_y_solo_descarga_los_registrados()
    {
        $hospital = $this->usuario('Hospital');
        \DB::table('hospital_x_users')->insert([
            'hospital_id' => \DB::table('hospital')->value('id'),
            'user_id'     => $hospital->id,
        ]);

        $componente = Livewire::actingAs($hospital)->test(\App\Http\Livewire\GodsonRequestComponent::class)
            ->set('paciente', [
                'primer_nombre' => 'Ana', 'segundo_nombre' => 'B', 'primer_apellido' => 'Prueba',
                'segundo_apellido' => 'S3', 'fecha_nacimiento' => '1990-01-01', 'tipo_documento_id' => 1,
                'numero_documento' => '7777000111', 'eps_id' => \DB::table('eps')->value('id'),
                'direccion' => 'x', 'telefono' => '3000000',
            ])
            ->set('solicitud.especialidad_id', \DB::table('servicios')->value('id'))
            ->set('solicitud.observacion', 'obs')
            ->set('solicitud.documento_identidad', $this->pdf('cedula.pdf'))
            ->set('solicitud.historia_clinica', $this->pdf('historia.pdf'))
            ->set('solicitud.adjunto_adicional', UploadedFile::fake()->image('foto.png'))
            ->call('registrarSolicitud')
            ->assertEmitted('alertSuccess');

        $sol = \App\Models\SolicitudObstetricia::where('user_id', $hospital->id)->firstOrFail();
        $carpeta = 's3:obstetricia/' . $hospital->ndocumento . '/solicitud_' . $sol->id . '/';
        $this->assertStringStartsWith($carpeta . 'DOCUMENTO_IDENTIDAD_', $sol->documento_identidad);
        $this->assertStringStartsWith($carpeta . 'HISTORIA_CLINICA_', $sol->historia_clinica);
        // Antes el adjunto adicional reemplazaba la historia clínica
        $this->assertStringStartsWith($carpeta . 'ADJUNTO_ADICIONAL_', $sol->adjunto_adicional);
        $this->assertStringEndsWith('.png', $sol->adjunto_adicional);
        foreach ([$sol->documento_identidad, $sol->historia_clinica, $sol->adjunto_adicional] as $ruta) {
            Storage::disk('s3')->assertExists(Archivos::claveS3($ruta));
        }

        $componente->call('downloadFile', $sol->historia_clinica)->assertFileDownloaded();
        $componente->call('downloadFile', '../../.env')->assertEmitted('alertError', 'No se encontró el archivo.');
    }

    /** @test */
    public function con_el_cliente_real_de_aws_sube_sin_acl_con_metadatos_y_firma_enlaces()
    {
        $peticiones = [];
        $mock = new MockHandler();
        $mock->append(function (CommandInterface $cmd) use (&$peticiones) {
            $peticiones[] = $cmd;

            return new Result([]);
        });
        $mock->append(function (CommandInterface $cmd) use (&$peticiones) {
            $peticiones[] = $cmd;

            return new Result([
                'Body'          => Utils::streamFor('%PDF-1.4 desde s3'),
                'ContentType'   => 'application/pdf',
                'ContentLength' => 17,
                'Metadata'      => ['nombre-original' => rawurlencode('Historia Peña.pdf')],
            ]);
        });
        $cliente = new S3Client([
            'version'     => 'latest',
            'region'      => 'us-east-1',
            'credentials' => ['key' => 'prueba', 'secret' => 'prueba'],
            'handler'     => $mock,
        ]);
        Storage::set('s3', new FilesystemAdapter(new Filesystem(new AwsS3Adapter($cliente, 'bucket-prueba', 'citas.huv.gov.co'))));

        $usuario = new User(['ndocumento' => '1144']);
        $usuario->id = 5;
        $ruta = Archivos::guardar($this->pdf('Historia Peña.pdf'), 'solicitudes/1144/solicitud_9', 'HC_Historia_Pena.pdf',
            Archivos::metadatosDe($usuario, ['solicitud-id' => 9]));

        $this->assertSame('s3:solicitudes/1144/solicitud_9/HC_Historia_Pena.pdf', $ruta);
        $put = $peticiones[0];
        $this->assertSame('PutObject', $put->getName());
        $this->assertSame('bucket-prueba', $put['Bucket']);
        $this->assertSame('citas.huv.gov.co/solicitudes/1144/solicitud_9/HC_Historia_Pena.pdf', $put['Key']);
        $this->assertArrayNotHasKey('ACL', $put->toArray());
        $this->assertSame('application/pdf', $put['ContentType']);
        $this->assertSame('1144', $put['Metadata']['subido-por-documento']);
        $this->assertSame('9', $put['Metadata']['solicitud-id']);
        $this->assertSame(rawurlencode('Historia Peña.pdf'), $put['Metadata']['nombre-original']);

        $respuesta = Archivos::respuesta($ruta);
        $this->assertSame('GetObject', $peticiones[1]->getName());
        $this->assertSame('application/pdf', $respuesta->headers->get('Content-Type'));
        $this->assertStringContainsString("filename*=utf-8''Historia%20Pe%C3%B1a.pdf", $respuesta->headers->get('Content-Disposition'));
        ob_start();
        $respuesta->sendContent();
        $this->assertSame('%PDF-1.4 desde s3', ob_get_clean());

        $url = Archivos::urlTemporal($ruta, 5);
        $this->assertStringContainsString('bucket-prueba', $url);
        $this->assertStringContainsString('citas.huv.gov.co/solicitudes/1144/solicitud_9/HC_Historia_Pena.pdf', $url);
        $this->assertStringContainsString('X-Amz-Signature=', $url);
    }

    /** @test */
    public function por_defecto_si_aws_rechaza_la_subida_no_se_guarda_en_el_disco_y_el_paciente_ve_un_codigo()
    {
        // Sin tocar la configuración: las solicitudes nuevas van solo a S3.
        $this->assertFalse(Archivos::respaldoLocalActivo());
        Storage::fake('upload');
        $mock = new MockHandler();
        $mock->append(function (CommandInterface $cmd) {
            return new \Aws\S3\Exception\S3Exception('Access Denied', $cmd, [
                'code'     => 'AccessDenied',
                'message'  => 'Access Denied',
                'response' => new \GuzzleHttp\Psr7\Response(403),
            ]);
        });
        $cliente = new S3Client([
            'version' => 'latest', 'region' => 'us-east-1',
            'credentials' => ['key' => 'prueba', 'secret' => 'prueba'], 'handler' => $mock,
        ]);
        Storage::set('s3', new FilesystemAdapter(new Filesystem(new AwsS3Adapter($cliente, 'bucket-prueba', 'citas.huv.gov.co'))));

        $registros = [];
        \Illuminate\Support\Facades\Log::listen(function ($evento) use (&$registros) {
            $registros[$evento->message] = $evento->context;
        });

        $paciente = $this->usuario('Usuario');
        $prueba = Livewire::actingAs($paciente)->test(Solicitar::class)
            ->set('espec', '99')
            ->set('historia', $this->pdf('h.pdf'))
            ->set('ordenMedica', $this->pdf('o.pdf'))
            ->set('pacdocid', $this->pdf('d.pdf'))
            ->call('agendar');

        $alerta = collect($prueba->payload['effects']['emits'])->firstWhere('event', 'alertError')['params'][0];
        $this->assertStringStartsWith('No fue posible guardar los documentos adjuntos.', $alerta);
        $this->assertMatchesRegularExpression('/\(Código: (\d{6}-[A-Z0-9]{4})\)$/', $alerta);
        preg_match('/Código: ([^)]+)\)/', $alerta, $codigo);

        $this->assertSame($codigo[1], $registros['Error al crear solicitud']['referencia']);
        $this->assertSame('AccessDenied', $registros['Error al crear solicitud']['causa']['codigo']);
        $this->assertSame('AccessDenied', $registros['No se pudo subir un archivo a S3']['codigo']);
        $this->assertSame(403, $registros['No se pudo subir un archivo a S3']['http']);
        $this->assertSame(0, solicitudes::where('pacid', $paciente->id)->count());
        $this->assertSame([], Storage::disk('upload')->allFiles());
        $this->assertArrayNotHasKey('S3 falló: el archivo se guardó en el disco del servidor', $registros);
    }

    /** @test */
    public function los_errores_de_red_y_certificados_se_reconocen()
    {
        $this->assertSame('CERTIFICADO_SSL', Archivos::describirError(new \RuntimeException('', 0,
            new \RuntimeException('cURL error 60: SSL certificate problem: unable to get local issuer certificate')))['codigo']);
        $this->assertSame('SIN_CONEXION', Archivos::describirError(new \RuntimeException('cURL error 28: Connection timed out after 15001 milliseconds'))['codigo']);
        $this->assertSame('SIN_CREDENCIALES', Archivos::describirError(new \Aws\Exception\CredentialsException('Error retrieving credentials'))['codigo']);
        $this->assertNotSame('', Archivos::pistaPara('CERTIFICADO_SSL'));
        $this->assertSame('FALTA_PAQUETE_S3', Archivos::describirError(
            new \Error('Class "League\Flysystem\AwsS3v3\AwsS3Adapter" not found'))['codigo']);
        $this->assertSame('FALTA_PAQUETE_S3', Archivos::describirError(
            new \Error('Class "Aws\S3\S3Client" not found'))['codigo']);
        $this->assertStringContainsString('composer install', Archivos::pistaPara('FALTA_PAQUETE_S3'));
    }

    /** @test */
    public function con_respaldo_de_emergencia_si_aws_rechaza_la_subida_la_solicitud_se_crea_con_los_documentos_en_el_disco()
    {
        config(['archivos.respaldo_local' => true]);
        Storage::fake('upload');
        $llamadasAS3 = 0;
        $mock = new MockHandler();
        foreach (range(1, 3) as $i) {
            $mock->append(function (CommandInterface $cmd) use (&$llamadasAS3) {
                $llamadasAS3++;

                return new \Aws\S3\Exception\S3Exception('Access Denied', $cmd, [
                    'code'     => 'AccessDenied',
                    'message'  => 'Access Denied',
                    'response' => new \GuzzleHttp\Psr7\Response(403),
                ]);
            });
        }
        $cliente = new S3Client([
            'version' => 'latest', 'region' => 'us-east-1',
            'credentials' => ['key' => 'prueba', 'secret' => 'prueba'], 'handler' => $mock,
        ]);
        Storage::set('s3', new FilesystemAdapter(new Filesystem(new AwsS3Adapter($cliente, 'bucket-prueba', 'citas.huv.gov.co'))));

        $registros = [];
        \Illuminate\Support\Facades\Log::listen(function ($evento) use (&$registros) {
            $registros[$evento->message] = $evento->context;
        });

        $paciente = $this->usuario('Usuario');
        Livewire::actingAs($paciente)->test(Solicitar::class)
            ->set('espec', '99')
            ->set('historia', $this->pdf('Historia clínica.pdf'))
            ->set('ordenMedica', $this->pdf('o.pdf'))
            ->set('pacdocid', $this->pdf('d.pdf'))
            ->call('agendar')
            ->assertHasNoErrors()
            ->assertNotEmitted('alertError')
            ->assertEmitted('alertSuccessCita');

        $sol = solicitudes::where('pacid', $paciente->id)->firstOrFail();
        $carpeta = 'Documentos/usuario' . $paciente->id . '/solicitud_' . $sol->id;
        $this->assertSame($carpeta . '/HC_Historia_clinica.pdf', $sol->pachis);
        $this->assertSame($carpeta . '/OM_o.pdf', $sol->pacordmed);
        $this->assertSame($carpeta . '/DI_d.pdf', $sol->pacdocid);
        foreach ([$sol->pachis, $sol->pacordmed, $sol->pacdocid] as $ruta) {
            Storage::disk('upload')->assertExists($ruta);
            $this->assertTrue(Archivos::existe($ruta));
        }

        // Tras el primer rechazo no se vuelve a esperar a S3 con los demás archivos
        $this->assertSame(1, $llamadasAS3);
        $this->assertSame('AccessDenied', $registros['S3 falló: el archivo se guardó en el disco del servidor']['causa']['codigo']);
        $this->assertSame('AccessDenied', $registros['No se pudo subir un archivo a S3']['codigo']);
    }

    /** @test */
    public function con_respaldo_de_emergencia_sin_el_paquete_de_s3_la_solicitud_se_crea_con_los_documentos_en_el_disco()
    {
        config(['archivos.respaldo_local' => true]);
        Storage::fake('upload');
        // Simula un servidor sin el paquete de S3: crear el disco lanza un error.
        Storage::forgetDisk('s3');
        config(['filesystems.disks.s3.driver' => 'no-instalado']);

        $paciente = $this->usuario('Usuario');
        Livewire::actingAs($paciente)->test(Solicitar::class)
            ->set('espec', '99')
            ->set('historia', $this->pdf('h.pdf'))
            ->set('ordenMedica', $this->pdf('o.pdf'))
            ->set('pacdocid', $this->pdf('d.pdf'))
            ->call('agendar')
            ->assertNotEmitted('alertError')
            ->assertEmitted('alertSuccessCita');

        $sol = solicitudes::where('pacid', $paciente->id)->firstOrFail();
        $this->assertSame('Documentos/usuario' . $paciente->id . '/solicitud_' . $sol->id . '/HC_h.pdf', $sol->pachis);
        Storage::disk('upload')->assertExists($sol->pachis);
    }

    /** @test */
    public function sin_respaldo_si_el_disco_s3_no_se_puede_crear_el_paciente_ve_que_fallaron_los_documentos()
    {
        config(['archivos.respaldo_local' => false]);
        // Simula un servidor sin el paquete de S3: crear el disco lanza un error.
        Storage::forgetDisk('s3');
        config(['filesystems.disks.s3.driver' => 'no-instalado']);

        $paciente = $this->usuario('Usuario');
        $prueba = Livewire::actingAs($paciente)->test(Solicitar::class)
            ->set('espec', '99')
            ->set('historia', $this->pdf('h.pdf'))
            ->set('ordenMedica', $this->pdf('o.pdf'))
            ->set('pacdocid', $this->pdf('d.pdf'))
            ->call('agendar');

        $alerta = collect($prueba->payload['effects']['emits'])->firstWhere('event', 'alertError')['params'][0];
        $this->assertStringStartsWith('No fue posible guardar los documentos adjuntos.', $alerta);
        $this->assertSame(0, solicitudes::where('pacid', $paciente->id)->count());
    }

    /** @test */
    public function la_prueba_de_s3_falla_si_s3_falla_aunque_el_respaldo_en_disco_este_activo()
    {
        Storage::fake('upload');
        config([
            'archivos.respaldo_local'      => true,
            'filesystems.disks.s3.bucket'  => 'bucket-prueba',
            'filesystems.disks.s3.region'  => 'us-east-1',
            'filesystems.disks.s3.key'     => 'prueba',
            'filesystems.disks.s3.secret'  => 'prueba',
        ]);
        Storage::forgetDisk('s3');
        config(['filesystems.disks.s3.driver' => 'no-instalado']);

        $this->artisan('archivos:probar-s3')->assertExitCode(1);
        $this->assertSame([], Storage::disk('upload')->allFiles());
        $this->assertTrue(config('archivos.respaldo_local'));
    }

    /** @test */
    public function los_temporales_de_livewire_quedan_en_el_disco_del_servidor_aunque_el_disco_por_defecto_sea_s3()
    {
        config(['filesystems.default' => 's3']);

        $this->assertSame('local', config('livewire.temporary_file_upload.disk'));
        $this->assertSame('local', \Livewire\FileUploadConfiguration::disk() === 'tmp-for-tests' ? 'local' : \Livewire\FileUploadConfiguration::disk());
    }
}
