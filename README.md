# Librería oficial de Venti para PHP

Acceso a la [API de Venti](https://docs.ventipay.com/) desde aplicaciones PHP, con tipos, reintentos seguros y verificación de webhooks.

- Sin dependencias: solo PHP y su extensión `curl`.
- Parámetros y respuestas con tipos, para tu editor y para PHPStan.
- Requiere PHP 8.1 o superior.

## Instalación

```bash
composer require ventipay/ventipay-php
```

## Inicio

Crea el cliente con tu API Key. La obtienes en el [Dashboard](https://dashboard.ventipay.com/) y puede ser de modo [live o test](https://docs.ventipay.com/reference/modes).

```php
require 'vendor/autoload.php';

use VentiPay\VentiPay;

$venti = new VentiPay('key_test_...');
```

La API Key es secreta: úsala solo en tu servidor y nunca en código que llegue al navegador.

Desde PHP 8.2 la librería deja la API Key y el secreto de tus webhooks fuera de la traza de un error. En PHP 8.1 eso depende de la configuración: usa `zend.exception_ignore_args = On`, que es el valor de producción de PHP.

## Recursos y acciones

Cada recurso de la API es una propiedad del cliente y cada acción es un método. Los nombres siguen la [Referencia de API](https://docs.ventipay.com/reference): `retrieve`, `list`, `create`, `update`, `delete` y las acciones propias de cada recurso.

```php
$checkout = $venti->checkouts->create([
    'currency' => 'clp',
    'items' => [['name' => 'Pedido #1042', 'unit_price' => 19990, 'quantity' => 1]],
    'success_url' => 'https://tu-tienda.cl/gracias',
]);

echo $checkout->id, ' ', $checkout->url;
```

Los parámetros de la operación se entregan en un arreglo, con los nombres de la referencia. Los métodos que actúan sobre un objeto reciben además su ID como primer argumento.

```php
$payment = $venti->payments->retrieve('pay_...');
$refunded = $venti->payments->refund('pay_...', ['amount' => 5000]); // el pago, ya con su reembolso
```

La respuesta es el objeto que entrega la API: sus campos se leen como propiedades (`$checkout->id`), con los mismos nombres de la referencia. Un campo que la API omite se lee como `null`. Los campos también se leen por llave (`$checkout['id']`) y se recorren con `foreach`. El objeto es de solo lectura; para guardarlo o serializarlo, `$checkout->toArray()` lo entrega como arreglo y `json_encode($checkout)` como el JSON que envió la API.

Las operaciones de la referencia que requieren la sesión de una persona (`Customer`) o de un usuario del Dashboard no están en la librería: no se pueden llamar con una API Key.

### Expandir objetos relacionados

Muchos objetos hacen referencia a otros por ID. Con `expand` la respuesta trae el objeto completo en lugar de solo su ID. Está disponible en las operaciones que lo documentan en la referencia, tanto de lectura como de escritura.

```php
$checkout = $venti->checkouts->retrieve('chk_...', ['expand' => ['customer']]);

echo $checkout->customer?->email;
```

## Listas y paginación

Una lista se entrega por páginas de hasta 200 objetos (10 por defecto). El método `list` devuelve la primera página, que se puede usar de tres formas.

Una página:

```php
$page = $venti->customers->list(['limit' => 50]);

echo count($page->data), ' ', $page->hasMore ? 'hay más' : 'es la última';
```

Todos los objetos, pidiendo las páginas siguientes a medida que se recorren:

```php
foreach ($venti->customers->list(['limit' => 100]) as $customer) {
    echo $customer->email, "\n";
}
```

Una lista con un máximo definido por ti:

```php
$customers = $venti->customers->list(['limit' => 200])->toList(limit: 1000);
```

Una lista iniciada con `ending_before` se recorre en sentido contrario, hacia el inicio.

Igual que un objeto, una página se entrega como arreglo con `$page->toArray()` y como el JSON que envió la API con `json_encode($page)`.

## Reintentos e idempotencia

La librería reintenta por ti las solicitudes que no alcanzaron a ejecutarse: errores de red, tiempos de espera agotados, respuestas `429`, `502`, `503` y `504`, y el `409` con que la API avisa que el primer intento de esa clave sigue en curso (`idempotency_key_in_use`). Una lectura (`GET`) se reintenta además ante una respuesta de error que es un `VentiPayUnknownError` (un `500`, por ejemplo), porque repetirla no cambia nada. Lo hace hasta 2 veces, esperando cada vez un poco más.

Para que reintentar una escritura sea seguro, cada `POST`, `PUT` y `DELETE` se envía con una clave de idempotencia (`Idempotency-Key`). La API ejecuta la operación una sola vez por clave y, ante un reintento, devuelve la respuesta original en vez de crear un segundo cargo.

Si tu propio sistema puede repetir una operación, por ejemplo al reprocesar un pedido después de una caída, entrega tú la clave. Las opciones de la solicitud van en un segundo arreglo, después de los parámetros:

```php
$checkout = $venti->checkouts->create(
    [
        'currency' => 'clp',
        'items' => [['name' => 'Pedido #1042', 'unit_price' => 19990, 'quantity' => 1]],
    ],
    ['idempotency_key' => 'pedido-1042'],
);
```

Ten presente que:

- Una clave vale por 24 horas y pertenece a una sola solicitud. Reutilizarla con otros parámetros responde `idempotency_key_reused`.
- Las respuestas con error también quedan guardadas. Si una solicitud falló y quieres intentarla de nuevo, usa una clave nueva.
- Un cargo rechazado o un parámetro inválido no se reintentan: son la respuesta de la API.

## Configuración

```php
use VentiPay\VentiPay;

$venti = new VentiPay(
    'key_test_...',
    baseUrl: 'https://api.ventipay.com/v1', // el servidor; este es el valor por defecto
    timeout: 30, // segundos por intento; 60 por defecto, 0 para no limitar
    maxRetries: 3, // reintentos; 2 por defecto, 0 para desactivarlos
    appInfo: ['name' => 'mi-plugin', 'version' => '1.2.0'], // identifica tu integración
);
```

Cada método recibe además un arreglo de opciones que valen solo para esa solicitud: `timeout` y `max_retries` en lugar de los del cliente, `idempotency_key` y `headers`. La API Key es la del cliente: para usar otra, crea otro cliente.

```php
$payment = $venti->payments->retrieve('pay_...', options: ['timeout' => 5, 'max_retries' => 0]);
```

`timeout` es el tiempo máximo de cada intento, desde que se conecta hasta que termina de llegar la respuesta. Con `0` la respuesta se espera sin límite; conectarse sigue teniendo el límite propio de curl, de 5 minutos.

La librería envía sus solicitudes con la extensión `curl`. Si necesitas otra configuración de red, como un proxy, entrega las opciones de curl con `httpClient`:

```php
use VentiPay\CurlHttpClient;
use VentiPay\VentiPay;

$venti = new VentiPay('key_test_...', httpClient: new CurlHttpClient([CURLOPT_PROXY => 'http://proxy.local:8080']));
```

`httpClient` recibe cualquier implementación de `VentiPay\HttpClient`, por si prefieres enviar las solicitudes con otro cliente HTTP o reemplazarlo en tus pruebas. En la tuya, marca el parámetro `$headers` de `send` con `#[\SensitiveParameter]`: lleva la API Key.

El cliente mantiene su conexión abierta para reutilizarla. Crea uno y compártelo en tu aplicación.

## Errores

Cuando la API responde con un error, el método lanza una subclase de `VentiPayError`.

```php
use VentiPay\VentiPayChargeError;
use VentiPay\VentiPayError;
use VentiPay\VentiPayInvalidError;

try {
    $venti->payments->authorize('pay_...', ['payment_method_id' => 'pm_...']);
} catch (VentiPayChargeError $error) {
    echo 'Cargo rechazado: ', $error->errorCode; // insufficient_funds, card_limit_exceeded, ...
} catch (VentiPayInvalidError $error) {
    echo 'Solicitud inválida: ', $error->errorCode, ' ', $error->detail;
} catch (VentiPayError $error) {
    echo $error->status, ' ', $error->type, ' ', $error->requestId;
}
```

| Clase | Cuándo ocurre |
|---|---|
| `VentiPayAuthError` | La API Key falta, no es válida, expiró o no tiene el permiso necesario. |
| `VentiPayInvalidError` | Un parámetro no es válido o el estado del objeto no permite la operación. |
| `VentiPayNotFoundError` | El objeto no existe. Es también un `VentiPayInvalidError`. |
| `VentiPayRequestError` | La solicitud era válida pero no pudo completarse. |
| `VentiPayChargeError` | Un cargo fue rechazado. `errorCode` trae el motivo. |
| `VentiPayIdempotencyError` | La clave de idempotencia está en uso por una solicitud que aún no responde. |
| `VentiPayRateLimitError` | Demasiadas solicitudes en poco tiempo. |
| `VentiPayUnknownError` | Algo falló en Venti, o la respuesta no es JSON. |
| `VentiPayConnectionError` | No se pudo conectar con la API. `VentiPayTimeoutError` es el caso en que no respondió a tiempo. |
| `VentiPaySignatureVerificationError` | La firma de un webhook no corresponde a su contenido. |

Una respuesta de error que no trae el formato de la API, como la página de un proxy, se clasifica por su estado HTTP: `401` y `403` como `VentiPayAuthError`, `404` como `VentiPayNotFoundError`, `409` como `VentiPayIdempotencyError`, `429` como `VentiPayRateLimitError`, cualquier otro `4xx` como `VentiPayInvalidError` y el resto como `VentiPayUnknownError`.

Cada error incluye:

- `errorCode`: el código del error. Es el valor para decidir qué hacer en tu código. (`getCode()`, propio de las excepciones de PHP, es un número y no lo trae.)
- `getMessage()`: la descripción del error. La que entrega la API viene en español; la de un error que detecta la librería antes de enviar la solicitud, o cuando no hubo respuesta, en inglés.
- `type`, `status`, `detail`, `messages`: el tipo de error, el estado HTTP y, cuando aplica, el detalle por campo.
- `requestId`: el identificador de la solicitud. Inclúyelo si escribes a soporte.

## Webhooks

Venti firma cada webhook con el secreto de tu endpoint y envía la firma en el encabezado `venti-signature`. `constructEvent` verifica la firma y entrega el evento.

La verificación necesita el cuerpo tal como llegó, antes de convertirlo desde JSON:

```php
use VentiPay\VentiPay;
use VentiPay\VentiPaySignatureVerificationError;

$venti = new VentiPay((string) getenv('VENTI_API_KEY'));

try {
    $event = $venti->webhooks->constructEvent(
        (string) file_get_contents('php://input'),
        $_SERVER['HTTP_VENTI_SIGNATURE'] ?? null,
        (string) getenv('VENTI_WEBHOOK_SECRET'),
    );
} catch (VentiPaySignatureVerificationError $error) {
    http_response_code(400);

    return;
}

if ($event->type === 'checkout.paid') {
    // $event->data es el objeto del evento, como arreglo
}
http_response_code(200);
```

Con Laravel o Symfony el cuerpo es `$request->getContent()` y el encabezado `$request->headers->get('venti-signature')`; lo demás es igual.

Un webhook con más de 5 minutos de antigüedad se rechaza. Puedes cambiar ese margen con `tolerance: segundos`.

Para probar tu endpoint sin esperar un evento real, `$venti->webhooks->generateTestHeader($body, $secret)` genera un encabezado válido para el cuerpo que le entregues. `verifySignature` recibe lo mismo que `constructEvent` y solo verifica la firma, sin entregar el evento. Los tres métodos son estáticos, así que también se pueden llamar sin un cliente: `VentiPay\Webhooks::constructEvent(...)`.

## Archivos

Las operaciones que reciben archivos los aceptan como `VentiPay\File`, creado desde una ruta o desde su contenido.

```php
use VentiPay\File;

$venti->disputes->uploadEvidence('dis_...', [
    'files' => [File::fromPath('boleta.pdf'), File::fromString($despacho, 'guia-de-despacho.pdf')],
]);
```

## Datos de la respuesta HTTP

El objeto que devuelve un método trae en `lastResponse` los datos de la respuesta HTTP en la que llegó:

```php
$customer = $venti->customers->retrieve('cus_...');
$response = $customer->lastResponse;

echo $response?->status; // 200
echo $response?->requestId; // identificador de la solicitud
echo $response?->idempotentReplayed ? 'guardada' : 'nueva'; // si es la respuesta guardada de una solicitud anterior
```

Solo lo trae el objeto que devolvió el método: en los objetos que ese contiene es `null`. En una lista, la página los trae en `$page->lastResponse`.

## Tipos

La librería incluye sus tipos: parámetros y respuestas de cada operación, errores y opciones. Se generan desde la especificación OpenAPI de la API, por lo que corresponden a lo que la API recibe y entrega.

Cada objeto de la API tiene su clase en `VentiPay\Types`, con sus campos declarados para tu editor. Los parámetros de cada método están descritos campo por campo, de modo que PHPStan avisa de un parámetro obligatorio que falta o de un valor del tipo equivocado.

```php
use VentiPay\Types\Checkout;

function total(Checkout $checkout): int
{
    return $checkout->amount;
}
```

Los tipos describen los objetos y no los restringen: un campo que la API agregue después de esta versión de la librería se lee igual, como cualquier otro.

## Desarrollo

Los recursos y sus tipos (`src/Resources/` y `src/Types/`) se generan desde `openapi/venti.json`, la especificación que publica la API. No se editan a mano.

```bash
composer install
curl -o openapi/venti.json https://api.ventipay.com/openapi/venti.json # actualiza la especificación
composer generate                   # regenera los recursos y sus tipos
composer names -- ../ventipay-node  # actualiza los nombres que deben tener los métodos
composer lint
composer analyse
composer test
```

Los nombres de los métodos salen de las rutas de la API y son los mismos de la [librería para Node.js](https://github.com/ventipay/ventipay-node). Una prueba los compara con `tests/fixtures/names.json`, que `scripts/node-names.php` escribe con el generador de esa librería a partir de `openapi/venti.json`.

Una versión se publica ejecutando el flujo **Release** de GitHub Actions sobre `main`: corre las pruebas en cada versión de PHP y crea la etiqueta `v` más `VentiPay::VERSION` (`v0.1.0`) con su release, que es lo que Packagist publica. Una versión con sufijo (`1.0.0-beta.1`) se publica como prerelease. Las etiquetas no se crean a mano.

## Soporte

- [Documentación de la API](https://docs.ventipay.com/)
- [Reportar un problema](https://github.com/ventipay/ventipay-php/issues)
