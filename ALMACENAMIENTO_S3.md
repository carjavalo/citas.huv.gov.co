# Almacenamiento de archivos en Amazon S3

Desde este cambio, **todo archivo que un usuario adjunta** en el aplicativo se guarda en
Amazon S3, en la carpeta `citas.huv.gov.co` del bucket. Los archivos que ya estaban en el
disco del servidor **no se mueven**: siguen allí y se siguen consultando igual que antes.
Así el disco deja de crecer y, a medida que las solicitudes viejas se atienden, todo queda
trabajando sobre S3.

**Regla:** las solicitudes de cita **nuevas** se guardan **solo en S3**, nunca en el disco del
servidor. Las **anteriores** siguen en el disco para que los consultores las consulten y las
atiendan; el certificado y los adjuntos que el consultor envía al agendar una de ellas sí van a
S3 (carpeta de esa solicitud). Si S3 falla, la solicitud nueva no se crea: el paciente ve el
error con un código y reintenta.

## Qué se guarda en S3

| Dónde se adjunta | Antes (disco del servidor) | Ahora (S3, dentro de `citas.huv.gov.co/`) |
|---|---|---|
| Solicitar cita (historia, orden, documento, autorización, soporte patología) | `public/Documentos/usuario{id}/solicitud_{id}/` | `solicitudes/{documento del paciente}/solicitud_{id}/HC_…, OM_…, DI_…, AU_…, SP_…` |
| Agendar cita: certificado y adjuntos que envía el personal | `public/Documentos/usuario{id}/solicitud_{solnum}/` | la misma carpeta de la solicitud: `CERT_…`, `ADJ1_…`, `ADJ2_…` |
| Campañas (imagen, video, PDF) | `storage/app/public/campanas/` | `campanas/{documento de quien la sube}/{imagenes\|videos\|pdfs}/` |
| Obstetricia (documento, historia, adjunto adicional) | `storage/obstetricia/solicitud/` | `obstetricia/{documento de quien la registra}/solicitud_{id}/` |
| Obstetricia: archivos con que se responde | `storage/obstetricia/files_telemedicina/` | `obstetricia/{documento de quien responde}/telemedicina/solicitud_{id}/` |

No van a S3 los Excel de *Mensajes masivos* e *Importar usuarios*: se procesan al momento y
no se guardan. Tampoco los archivos temporales de Livewire mientras el usuario sube un archivo.

### Cómo se identifica cada archivo

* **Quién lo subió:** la carpeta lleva el número de documento del usuario (del paciente en
  las solicitudes de cita), y cada archivo tiene metadatos en S3 (*Propiedades → Metadatos*):
  `subido-por-id`, `subido-por-documento`, `subido-el`, `solicitud-id`, `solicitud-numero`,
  `paciente-documento`, `tipo-documento` y `nombre-original` (codificado para URL).
* **A qué solicitud pertenece:** la carpeta usa el **id** de la solicitud, que es único y nunca
  se repite. Así un documento no puede quedar en la carpeta de otra solicitud.

## Cómo convive lo nuevo con lo anterior

En la base de datos, las rutas de S3 llevan el prefijo `s3:` y las del disco no:

    s3:solicitudes/1144000111/solicitud_8812/HC_historia.pdf   → en S3
    Documentos/usuario58316/solicitud_3/HC_historia.pdf          → en el disco, como siempre

Todo lo que guarda, muestra, adjunta a un correo o borra un archivo pasa por
`app/Support/Archivos.php`, que decide por el prefijo dónde está cada uno. Por eso los
enlaces "Ver" de las solicitudes, el correo de la cita, el reenvío de citaciones, la descarga
en obstetricia y las campañas funcionan igual con archivos viejos y nuevos.

* El bucket es **privado**. Los enlaces "Ver" de las solicitudes siguen siendo del aplicativo
  (`https://citas.huv.gov.co/documento/ver/...`): el aplicativo revisa quién lo pide y, si un
  documento nuevo (`s3:`) se puede ver, **redirige a un enlace temporal firmado de S3**
  (`https://{bucket}.s3.amazonaws.com/citas.huv.gov.co/solicitudes/...`), y el navegador abre
  el documento directamente desde Amazon. Ese enlace vence en `ARCHIVOS_MINUTOS_URL_DOCUMENTOS`
  minutos (15 por defecto); si vence, se vuelve a pulsar "Ver". Los documentos anteriores (sin
  `s3:`) se siguen sirviendo desde el disco del servidor, como siempre.
  Con `ARCHIVOS_VER_DIRECTO_S3=false` el servidor descarga el documento de S3 y lo transmite
  (la dirección de S3 no llega al navegador; útil si una red bloquea `*.amazonaws.com`).
* Las campañas (que se ven en la página de ingreso) usan `/campanas/archivo/{id}/{tipo}`, que
  redirige a un enlace temporal de S3 (válido `ARCHIVOS_MINUTOS_URL` minutos).

## Cambios de seguridad incluidos

* Un documento de una solicitud de cita (viejo o nuevo) solo lo puede ver el paciente al que
  pertenece o un usuario con el permiso `citas.consulta.solicitudes` (consultores,
  coordinadores, administradores, Super Admin). Antes lo podía abrir cualquier usuario con
  sesión que tuviera el enlace.
* Un documento de S3 solo se entrega si está registrado en la solicitud que indica su ruta.
* Obstetricia: la descarga solo entrega archivos registrados en una solicitud (antes aceptaba
  cualquier ruta enviada desde el navegador), y a un usuario de hospital solo los de su hospital.
* Se quitaron las rutas públicas de prueba `/prueba-s3` (listaba el bucket) y `/prueba`
  (devolvía todas las solicitudes sin pedir ingreso).

## Errores corregidos de paso

* Obstetricia: el "adjunto adicional" se guardaba en el campo de la historia clínica y la
  reemplazaba. Ahora cada documento queda en su campo.
* Si un archivo no se puede guardar en S3, la solicitud no queda registrada
  a medias: se borran los archivos ya subidos y la solicitud, y el usuario ve el error para
  reintentar. Lo mismo al agendar una cita y en campañas.
* Al editar una campaña, el archivo anterior se borra solo cuando el nuevo ya quedó guardado.

## Configuración (.env)

```
FILESYSTEM_DRIVER=local          # se deja así
AWS_ACCESS_KEY_ID=...
AWS_SECRET_ACCESS_KEY=...
AWS_DEFAULT_REGION=us-east-1     # región del bucket
AWS_BUCKET=...                   # nombre del bucket
AWS_ROOT=citas.huv.gov.co        # carpeta del aplicativo dentro del bucket
AWS_USE_PATH_STYLE_ENDPOINT=false
ARCHIVOS_DISCO=s3                # s3 (normal) | local (solo emergencia)
ARCHIVOS_RESPALDO_LOCAL=false    # true solo en emergencia: si S3 falla, guardar en el disco
ARCHIVOS_MINUTOS_URL=60
ARCHIVOS_VER_DIRECTO_S3=true     # "Ver" abre el documento directo desde S3
ARCHIVOS_MINUTOS_URL_DOCUMENTOS=15
```

* **No cambiar `AWS_ROOT` después de empezar a usar S3**: las rutas se guardan relativas a esa
  carpeta.
* **Dejar `FILESYSTEM_DRIVER=local`**. Los archivos temporales de cada subida (Livewire) quedan
  siempre en el servidor (`storage/app/livewire-tmp`), aunque se cambie ese valor.
* `AWS_CA_BUNDLE` (opcional): ruta de un `cacert.pem`, solo si el PHP del servidor no tiene
  certificados raíz y no se puede corregir el php.ini.
* Si `citas.huv.gov.co` fuera el nombre del bucket y no una carpeta: `AWS_BUCKET=citas.huv.gov.co`,
  `AWS_ROOT=` vacío y `AWS_USE_PATH_STYLE_ENDPOINT=true` (por los puntos en el nombre).
* El usuario de AWS necesita, sobre `citas.huv.gov.co/*` del bucket: `s3:PutObject`,
  `s3:GetObject`, `s3:DeleteObject` y `s3:ListBucket` (este último para borrar la carpeta de una
  solicitud). No hace falta habilitar ACL ni acceso público: los archivos quedan privados.
* **Emergencia:** si S3 deja de responder, `ARCHIVOS_DISCO=local` hace que los archivos nuevos se
  guarden otra vez en el disco, en las carpetas de antes. Los que ya están en S3 siguen
  necesitando S3 para verse.

### Instalar en el servidor

La carpeta `vendor` no está en git: al subir el código, el paquete de S3 no llega solo. En el
servidor, en la carpeta del proyecto:

```
php -v                                         # debe ser 8.1 o superior
cp -r vendor vendor_respaldo                   # respaldo, por si hay que volver atrás
composer install --no-dev --optimize-autoloader
```

`composer install` deja `vendor` igual a `composer.lock` (las mismas versiones con que se probó).
El paquete `aws/aws-sdk-php` de ese archivo necesita PHP 8.1 o superior, también en el PHP que usa
el sitio web (en cPanel: *MultiPHP Manager*). Sin el paquete, `archivos:probar-s3` dice
`Falta el paquete de S3` y el log de las solicitudes muestra el código `FALTA_PAQUETE_S3`.

### Después de editar el .env

```
php artisan config:clear
php artisan archivos:probar-s3
php artisan queue:restart
```

`archivos:probar-s3` revisa el entorno (extensiones de PHP, paquete de AWS, configuración en
caché, carpeta de temporales) y luego sube un archivo de prueba a `citas.huv.gov.co/pruebas/`, lo
lee, genera un enlace temporal y lo borra. Si todo sale OK, el aplicativo ya guarda en S3. Si
falla, muestra el código de AWS y qué revisar.
`queue:restart` hace que el proceso que envía los correos tome el código nuevo. Si el servidor
usa OPcache, reinicie también Apache / PHP-FPM después de copiar el código nuevo.

## Respaldo en disco (solo emergencia, desactivado)

Por defecto (`ARCHIVOS_RESPALDO_LOCAL=false`) los archivos nuevos van **solo a S3**. Solo si se
pone `ARCHIVOS_RESPALDO_LOCAL=true` en el `.env` (p. ej. mientras se corrige una falla de S3 y no
se quiere frenar a los pacientes), cuando S3 no acepta un archivo (sin
conexión, llaves, permisos, paquete no instalado...), el archivo se guarda en el disco del
servidor, en la misma carpeta que con `ARCHIVOS_DISCO=local`, y la solicitud se crea normalmente.
Esos archivos se consultan como los anteriores (su ruta no lleva `s3:`).

* El usuario no ve ningún error, así que **hay que revisar el log**: cada archivo que se fue al
  disco deja la línea `S3 falló: el archivo se guardó en el disco del servidor`, con la causa
  (`causa.codigo`, ver la tabla de abajo).
* Tras un fallo de S3, durante un minuto los siguientes archivos van directo al disco, sin
  esperar otra vez a Amazon (así una solicitud con varios documentos no agota el tiempo de PHP).
* `php artisan archivos:probar-s3` prueba S3 **sin** respaldo: si dice OK, S3 funciona.
* Al resolver la falla, vuelva a `ARCHIVOS_RESPALDO_LOCAL=false` y ejecute `php artisan config:clear`.

Para encontrar los archivos que se fueron al disco:

```
findstr /C:"S3 falló" storage\logs\laravel.log          (Windows)
grep "S3 falló" storage/logs/laravel.log                (Linux)
```

## Si una solicitud no se puede crear

Pasa cuando un documento no se pudo guardar en S3. El paciente ve un mensaje con un código, por
ejemplo:

    No fue posible guardar los documentos adjuntos. Por favor intente nuevamente en unos minutos. (Código: 124133-K7QZ)

Ese código está en `storage/logs/laravel.log` del servidor, en la línea `Error al crear solicitud`
(campo `referencia`). Justo antes está la línea `No se pudo subir un archivo a S3` con el código de
AWS (`codigo`), que dice la causa:

| Código | Qué revisar |
|---|---|
| `FALTA_PAQUETE_S3` | El servidor no tiene el paquete de S3: `composer install --no-dev --optimize-autoloader` (ver "Instalar en el servidor") |
| `AccessDenied` | Permisos del usuario de AWS sobre la carpeta, o una condición de la política del bucket |
| `InvalidAccessKeyId` / `SignatureDoesNotMatch` | Llaves del `.env` (espacios, comillas, llave desactivada) |
| `NoSuchBucket` | `AWS_BUCKET` |
| `PermanentRedirect...` / `AuthorizationHeaderMalformed` | `AWS_DEFAULT_REGION` no es la región del bucket |
| `CERTIFICADO_SSL` (cURL error 60) | El PHP del sitio web no tiene certificados raíz: `curl.cainfo` y `openssl.cafile` en su php.ini, o `AWS_CA_BUNDLE=ruta\a\cacert.pem` en el `.env` |
| `SIN_CONEXION` | DNS o firewall: el servidor debe poder salir por HTTPS (443) a `*.amazonaws.com`. Si usa proxy: `AWS_PROXY=http://servidor:puerto` en el `.env` |
| `SIN_CREDENCIALES` | Llaves vacías, o configuración en caché: `php artisan config:clear` |
| `RequestTimeTooSkewed` | La hora del servidor |

Si el mensaje no dice "documentos adjuntos", el error es de otra parte (base de datos, código no
copiado completo, etc.) y el detalle está en la misma línea `Error al crear solicitud`.

## Pruebas automáticas

`tests/Feature/AlmacenamientoArchivosTest.php` (S3 simulado, sin conexión a AWS; usa la base de
datos del `.env` dentro de una transacción que se deshace):

```
php vendor/bin/phpunit tests/Feature/AlmacenamientoArchivosTest.php
php vendor/bin/phpunit tests/Feature/LimpiezaDocumentosAntiguosTest.php
```

Ojo: no correr toda la carpeta `tests/`. Las pruebas de Jetstream que traía el proyecto usan
`RefreshDatabase` y **borran la base de datos** configurada en el `.env`.

## Verificación de documentos

`php artisan solicitudes:verificar-integridad` revisa que existan los documentos de todas las
solicitudes, en S3 o en el disco. El script `verificar_integridad_solicitudes.php`, que corre
tras cada solicitud nueva, omite los de S3.

## Limpieza de documentos antiguos del disco

Para liberar espacio en el disco del servidor, `solicitudes:limpiar-documentos-antiguos` borra de
`public/Documentos` los documentos de las solicitudes de cita **creadas hasta el 2025-12-31** que:

* están **rechazadas** (estado `Rechazada` o `Rechazado`): los archivos que tienen registrados, o
* fueron **eliminadas** (ya no están en la base de datos): las carpetas
  `Documentos/usuario{id}/solicitud_{n}` en las que ninguna solicitud tiene archivos.

Lo que **nunca** borra, para que las solicitudes que se conservan (todas las de 2026 y las
antiguas que no están rechazadas) sigan viendo sus documentos:

* un archivo que use cualquier otra solicitud (se compara sin distinguir mayúsculas ni
  codificación). Antes de 2026 la carpeta se numeraba contando carpetas, y una solicitud nueva
  podía quedar en la carpeta, y hasta en el mismo archivo, de una vieja;
* un archivo modificado después del 2025-12-31;
* una carpeta que aparezca en un correo en cola o fallido (tablas `jobs` y `failed_jobs`);
* nada de S3 ni fuera de `public/Documentos`.

La base de datos no se modifica: en una solicitud rechazada antigua, "Ver" dirá "Documento no
encontrado". Las carpetas que quedan vacías se borran.

En el servidor, en la carpeta del proyecto:

```
php artisan solicitudes:limpiar-documentos-antiguos              # 1. simulación: no borra nada
php artisan solicitudes:limpiar-documentos-antiguos --ejecutar   # 2. borra (pide confirmación)
```

Cada ejecución muestra cuántos archivos y MB se liberan, qué se conserva y por qué, y deja un
informe CSV (se abre en Excel) en `storage/app/limpieza-documentos/`. **Revise la simulación y
saque una copia de `public/Documentos` antes de ejecutar: lo borrado no se recupera.**

Opciones: `--hasta=AAAA-MM-DD` (otra fecha de corte), `--estados=Rechazada,Rechazado`,
`--sin-eliminadas` (solo rechazadas), `--forzar` (sin confirmación, para tareas programadas).
