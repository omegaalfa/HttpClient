# Casos de uso do Omegaalfa HttpClient

[English](USE_CASES.md) | Português (Brasil)

Este guia mostra como resolver tarefas comuns com o `AsyncHttpClient`. Ele
complementa a [referência e os exemplos do README](../README.pt-BR.md) com fluxos mais
completos: consultar uma API, tratar erros, buscar páginas, limitar concorrência,
baixar arquivos, acompanhar eventos e testar sem rede.

## Antes de começar

Instale a biblioteca e carregue o autoloader do Composer:

```sh
composer require omegaalfa/http-client
```

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';
```

O primeiro exemplo é um arquivo completo. Os exemplos seguintes são trechos para
usar depois do autoloader: considere que `$client` foi criado como no primeiro
exemplo e que `$api` foi configurado na seção 2. As linhas `use` mostram os
imports relevantes; ao copiar vários trechos para o mesmo arquivo, reúna os
imports no início, logo após `require`.

## Qual método devo usar?

| O que você precisa fazer | Método recomendado |
|---|---|
| Fazer uma requisição e receber o corpo inteiro | `get()`, `post()` ou outro método HTTP + `await()` |
| Esperar várias requisições e manter suas chaves | `awaitAll()` |
| Continuar mesmo se algumas requisições falharem | `awaitSettled()` |
| Usar o primeiro resultado disponível | `awaitAny()` ou `race()` |
| Limitar quantas requisições ficam ativas ao mesmo tempo | `Semaphore` + Tasks |
| Processar um corpo grande aos poucos | `streamGet()` e `readChunk()` |
| Ler uma resposta de eventos SSE | `streamSseGet()` ou `streamSsePost()` |
| Testar seu código sem abrir uma conexão | `MockTransport` |

`AsyncHttpClient` executa I/O cooperativo com Fibers usando o pacote
`omegaalfa/async-loop`. Ele não executa código PHP de CPU em paralelo. Quando
uma Task espera por rede ou timer, o Loop compartilhado pode avançar outra Task.

## 1. Consultar uma API e tratar o resultado

Os métodos HTTP devolvem uma `Task`. Use `await()` para receber a resposta. Uma
resposta HTTP como 404 ou 500 **não é uma exceção por si só**; verifique o status
com `successful()` ou `failed()`.

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Omegaalfa\HttpClient\Http\AsyncHttpClient;
use Omegaalfa\HttpClient\Http\Exceptions\ConnectionException;
use Omegaalfa\HttpClient\Http\Exceptions\TimeoutException;
use function Omegaalfa\HttpClient\Http\await;

$client = new AsyncHttpClient();

try {
    $response = await($client->get(
        'https://jsonplaceholder.typicode.com/todos/1'
    ));

    if ($response->failed()) {
        fprintf(STDERR, "A API respondeu HTTP %d\n", $response->status());
        exit(1);
    }

    $todo = $response->json();
    echo $todo['title'] . PHP_EOL;
} catch (TimeoutException|ConnectionException $error) {
    fprintf(STDERR, "Não foi possível obter a resposta: %s\n", $error->getMessage());
    exit(1);
}
```

`Response::json()` decodifica JSON e lança `JsonException` se o corpo não for
JSON válido. Use `text()` para texto ou `body()` para obter os bytes do corpo.

## 2. Criar um cliente reutilizável para sua API

Use uma URL base e opções comuns para evitar repetir endereço, autenticação e
headers em cada chamada. As opções fluentes devolvem um novo cliente; a
configuração do cliente original não é alterada.

```php
use Omegaalfa\HttpClient\Http\AsyncHttpClient;
use function Omegaalfa\HttpClient\Http\await;

$token = getenv('API_TOKEN');
if ($token === false || $token === '') {
    throw new RuntimeException('Defina a variável de ambiente API_TOKEN.');
}

$api = (new AsyncHttpClient())
    ->withBaseUrl('https://api.example.com/v1/')
    ->withBearerToken($token)
    ->withUserAgent('MinhaAplicacao/1.0')
    ->withHeader('Accept', 'application/json')
    ->withKeepAlive(true)
    ->connectTimeout(2.0)
    ->readTimeout(5.0)
    ->totalTimeout(8.0);

// Como a URL não começa com “/”, ela é resolvida abaixo de /v1/.
$response = await($api->get('customers/42'));
```

Guarde tokens em variáveis de ambiente ou em um gerenciador de segredos. Não os
coloque no código-fonte, em mensagens de erro ou em logs.

## 3. Enviar JSON, formulário ou arquivo

Um array passado como corpo é serializado como JSON por padrão:

```php
$response = await($api->post('orders', body: [
    'customer_id' => 42,
    'items' => [
        ['sku' => 'BOOK-1', 'quantity' => 2],
    ],
]));

if ($response->successful()) {
    echo 'Pedido criado: ' . $response->json()['id'] . PHP_EOL;
}
```

Para enviar `application/x-www-form-urlencoded`, defina o `Content-Type`:

```php
$tokenResponse = await($api->post(
    'oauth/token',
    body: ['grant_type' => 'client_credentials', 'scope' => 'orders:read'],
    headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
));
```

Para multipart, use `MultipartBuilder`. O arquivo é copiado em blocos para um
buffer temporário e não precisa ser carregado inteiro em uma string PHP:

```php
use Omegaalfa\HttpClient\Http\MultipartBuilder;

$form = MultipartBuilder::make()
    ->field('description', 'Relatório mensal')
    ->file('document', __DIR__ . '/report.pdf', 'report.pdf', 'application/pdf');

$response = await($api->post('reports', multipart: $form));
```

## 4. Buscar várias informações em conjunto

Inicie todas as Tasks antes de aguardá-las. Assim, as requisições podem avançar
concorrentemente em vez de esperar uma por uma.

```php
use function Omegaalfa\HttpClient\Http\awaitAll;

$responses = awaitAll([
    'profile' => $api->get('customers/42'),
    'orders' => $api->get('customers/42/orders'),
    'recommendations' => $api->get('customers/42/recommendations'),
]);

$dashboard = [
    'profile' => $responses['profile']->json(),
    'orders' => $responses['orders']->json(),
    'recommendations' => $responses['recommendations']->json(),
];
```

`awaitAll()` mantém as chaves e a ordem de entrada. Se uma Task falhar, ele
aguarda as demais para observar todos os resultados e propaga a primeira exceção
na ordem das chaves. As outras Tasks não são canceladas automaticamente.

## 5. Reunir resultados quando algumas chamadas podem falhar

Use `awaitSettled()` quando quiser examinar cada resultado sem interromper o
grupo na primeira exceção. Erros HTTP 4xx/5xx chegam como respostas normais; o
estado `rejected` representa falhas como timeout ou conexão.

```php
use function Omegaalfa\HttpClient\Http\awaitSettled;

$results = awaitSettled([
    'customer' => $api->get('customers/42'),
    'orders' => $api->get('customers/42/orders'),
    'alerts' => $api->get('customers/42/alerts'),
]);

foreach ($results as $name => $result) {
    if ($result['state'] === 'rejected') {
        error_log($name . ' falhou: ' . $result['reason']->getMessage());
        continue;
    }

    $response = $result['value'];
    if ($response->failed()) {
        error_log($name . ' respondeu HTTP ' . $response->status());
        continue;
    }

    echo $name . ' carregado' . PHP_EOL;
}
```

Para trabalhar só com a primeira resposta concluída, veja `awaitAny()` e
`race()` no README. Essas funções também não cancelam automaticamente as
requisições restantes.

## 6. Percorrer páginas de uma coleção

Paginação é naturalmente sequencial quando a página atual informa qual é a
próxima. O argumento `query` monta os parâmetros da URL:

```php
$allItems = [];
$page = 1;

do {
    $response = await($api->get('products', [
        'page' => $page,
        'per_page' => 100,
    ]));

    if ($response->failed()) {
        throw new RuntimeException('A API respondeu HTTP ' . $response->status());
    }

    $payload = $response->json();
    array_push($allItems, ...$payload['items']);
    $page = $payload['next_page'] ?? null;
} while ($page !== null);

echo count($allItems) . ' produtos carregados' . PHP_EOL;
```

Se a API fornecer uma lista de URLs de páginas independentes, você pode criar
uma Task para cada URL e reuni-las com `awaitAll()`. Para muitas páginas, use o
limite de concorrência da próxima seção.

## 7. Limitar o número de requisições simultâneas

Enviar milhares de Tasks de uma vez pode pressionar a API ou consumir muitos
descritores de arquivo. `Semaphore` limita quantas operações entram na seção
concorrente. Neste exemplo, no máximo seis chamadas HTTP ficam ativas de cada
vez:

```php
use Omegaalfa\Loop\Semaphore;
use function Omegaalfa\HttpClient\Http\awaitAll;
use function Omegaalfa\Loop\async;

$limit = new Semaphore(6);
$urls = [
    'https://api.example.com/items/1',
    'https://api.example.com/items/2',
    'https://api.example.com/items/3',
    // ...mais URLs
];

$tasks = [];
foreach ($urls as $url) {
    $tasks[] = async(static function () use ($limit, $api, $url) {
        return $limit->withPermit(static function () use ($api, $url) {
            return $api->get($url)->await();
        });
    });
}

$responses = awaitAll($tasks);
```

O `finally` interno do `Semaphore` libera o espaço mesmo se a operação lançar
uma exceção. A Task que falhar ainda faz `awaitAll()` propagar a falha; use
`awaitSettled()` se precisar coletar falhas individualmente.

## 8. Baixar um arquivo grande sem guardar tudo na memória

`get()` materializa o corpo completo como uma string. Para arquivos grandes,
use `streamGet()` e grave cada bloco diretamente no arquivo:

```php
$stream = await($api->streamGet('https://downloads.example.com/archive.zip'));
if ($stream->status() < 200 || $stream->status() >= 300) {
    $status = $stream->status();
    $stream->close();
    throw new RuntimeException('Download falhou com HTTP ' . $status);
}

$destination = fopen(__DIR__ . '/archive.zip', 'wb');
if ($destination === false) {
    $stream->close();
    throw new RuntimeException('Não foi possível criar o arquivo de destino.');
}

try {
    while (($chunk = $stream->readChunk(64 * 1024)) !== null) {
        $offset = 0;
        while ($offset < strlen($chunk)) {
            $written = fwrite($destination, substr($chunk, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Falha ao gravar o arquivo baixado.');
            }
            $offset += $written;
        }
    }
} finally {
    fclose($destination);
    $stream->close();
}
```

Pare de ler ou feche o stream se decidir abandonar o download. `consume()` é
mais simples, mas junta todos os blocos em uma string e, portanto, usa memória
proporcional ao tamanho do corpo.

## 9. Consumir uma API de eventos SSE

SSE mantém uma conexão aberta e entrega mensagens ao longo do tempo. Use
`streamSseGet()` ou `streamSsePost()` e processe os eventos conforme chegam:

```php
$events = await($api->streamSseGet('https://api.example.com/events'));

try {
    foreach ($events as $event) {
        echo '[' . ($event->event() ?? 'message') . '] ';
        echo $event->data() . PHP_EOL;

        if ($event->done()) {
            break;
        }
    }
} finally {
    $events->close();
}
```

Para APIs que encerram com `data: [DONE]`, exija o marcador explicitamente:

```php
use Omegaalfa\HttpClient\Http\AsyncHttpClient;

$events = await($api->streamSsePost(
    'https://api.example.com/generate',
    body: ['prompt' => 'Explique Fibers em uma frase.'],
    requireDone: true,
    completionDetector: AsyncHttpClient::doneMarkerCompletionDetector(),
));
```

Sem `requireDone: true`, o fim normal da conexão encerra o stream sem exigir um
evento especial. Se sair de um `foreach` antes do fim, o stream é fechado.

## 10. Configurar timeouts e retentativas

Os timeouts são expressos em segundos. `totalTimeout` limita o tempo total da
operação, incluindo conexão, leitura, redirects e tentativas. `withRetries(n)`
define tentativas adicionais; por exemplo, `withRetries(2)` pode fazer até três
tentativas no total.

```php
use Omegaalfa\HttpClient\Http\AsyncHttpClient;
use Omegaalfa\HttpClient\Http\Exceptions\HttpException;
use function Omegaalfa\HttpClient\Http\await;

$resilientClient = (new AsyncHttpClient())
    ->connectTimeout(2.0)
    ->readTimeout(4.0)
    ->writeTimeout(4.0)
    ->totalTimeout(9.0)
    ->withRetries(2)
    ->withRetryDelay(200)
    ->withExponentialBackoff();

try {
    $response = await($resilientClient->get('https://api.example.com/status'));
    if ($response->failed()) {
        throw new RuntimeException('Resposta HTTP ' . $response->status());
    }
} catch (HttpException $error) {
    // Inclui ConnectionException e TimeoutException.
    error_log($error->getMessage());
}
```

O cliente repete automaticamente GET, HEAD, OPTIONS, PUT e DELETE após falhas
de conexão, timeout ou respostas 5xx. POST e PATCH não são repetidos
automaticamente, para evitar duplicar operações que podem criar efeitos no
servidor. Se um POST for seguro para repetição, implemente uma chave de
idempotência conforme o contrato da sua API.

## 11. Manter cookies entre chamadas

Um cliente mantém um `CookieJar` para receber cookies e enviá-los nas próximas
chamadas compatíveis com domínio, caminho e HTTPS. Você também pode adicionar um
cookie manual:

```php
use Omegaalfa\HttpClient\Http\AsyncHttpClient;
use function Omegaalfa\HttpClient\Http\await;

$sessionClient = (new AsyncHttpClient())
    ->withBaseUrl('https://shop.example.com')
    ->withCookie('locale', 'pt-BR', 'shop.example.com');

$firstPage = await($sessionClient->get('/login'));
$accountPage = await($sessionClient->get('/account'));
```

Clientes derivados pelas opções fluentes recebem armazenamento de cookies
independente. Para uma sessão compartilhada, reutilize a mesma instância do
cliente.

## 12. Testar seu código sem acessar a rede

Injete `MockTransport` no cliente. A fila de respostas torna o teste previsível
e permite conferir a requisição produzida:

```php
use Omegaalfa\HttpClient\Http\AsyncHttpClient;
use Omegaalfa\HttpClient\Http\Headers;
use Omegaalfa\HttpClient\Http\Response;
use Omegaalfa\HttpClient\Http\Testing\MockTransport;
use function Omegaalfa\HttpClient\Http\await;

$transport = new MockTransport([
    new Response(
        201,
        new Headers(['Content-Type' => 'application/json']),
        '{"id":123,"state":"created"}'
    ),
]);
$client = new AsyncHttpClient(transport: $transport);

$response = await($client->post(
    'https://api.example.com/orders',
    body: ['sku' => 'BOOK-1']
));

assert($response->status() === 201);
assert($response->json()['id'] === 123);
assert($transport->lastRequest()?->method === 'POST');
assert($transport->lastRequest()?->headers->get('Content-Type') === 'application/json');
```

Você também pode colocar uma exceção na fila do mock para testar falhas de
conexão, ou usar `MockTransport::stream()` para exercitar código de streaming.

## Dúvidas comuns

### Por que `await()` ainda é necessário?

`$client->get()` cria e agenda uma Task. `await()` espera essa Task terminar e
entrega o `Response`. Para concorrência, crie primeiro as Tasks e aguarde-as em
conjunto com `awaitAll()`; não espere cada chamada dentro do mesmo laço de
criação.

### HTTP 404 lança uma exceção?

Não. HTTP é uma resposta válida do protocolo. Verifique `status()`,
`successful()` ou `failed()`. Exceções são usadas para falhas como conexão,
timeout, resposta malformada ou JSON inválido ao chamar `json()`.

### O cliente usa uma thread por requisição?

Não. As Tasks usam Fibers no mesmo processo PHP. A concorrência ajuda sobretudo
quando há espera por I/O; código de CPU pesado ou funções bloqueantes ainda
ocupam o processo.

### Qual é a diferença entre `get()` e `streamGet()`?

`get()` retorna um `Response` cujo corpo completo fica em memória. `streamGet()`
retorna um `StreamResponse` para ler o corpo em blocos. Ambos os caminhos
descomprimem `Content-Encoding: gzip` incrementalmente, respeitando o limite de
saída configurado por `RequestOptions::withMaxDecompressedBytes()`.

### Preciso fechar uma resposta de streaming?

Quando consumir a resposta até o fim, ela é fechada automaticamente. Se parar
antes, chame `close()` em `StreamResponse` ou `SseStream` para liberar a conexão.

## Veja também

- [README e referência da API](../README.pt-BR.md)
- [Documentação do `omegaalfa/async-loop`](https://github.com/omegaalfa/async-loop)
- [Relatório de benchmark](../BENCHMARK_REPORT.pt-BR.md)
