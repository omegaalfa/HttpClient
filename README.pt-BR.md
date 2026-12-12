<p align="center">
  <img src="docs/assets/omegaalfa-httpclient-banner.svg" alt="Omegaalfa HttpClient" width="100%">
</p>

<p align="center">
  <a href="https://packagist.org/packages/omegaalfa/http-client"><img src="https://img.shields.io/packagist/v/omegaalfa/http-client?style=flat-square&color=0ea5a4" alt="Versão estável mais recente"></a>
  <a href="https://packagist.org/packages/omegaalfa/http-client"><img src="https://img.shields.io/packagist/dm/omegaalfa/http-client?style=flat-square&color=0ea5a4" alt="Downloads mensais"></a>
  <a href="https://github.com/omegaalfa/HttpClient/actions/workflows/ci.yaml"><img src="https://github.com/omegaalfa/HttpClient/actions/workflows/ci.yaml/badge.svg" alt="Status da integração contínua"></a>
  <a href="https://github.com/omegaalfa/HttpClient/blob/main/LICENSE"><img src="https://img.shields.io/github/license/omegaalfa/HttpClient?style=flat-square&color=0ea5a4" alt="Licença MIT"></a>
  <a href="https://www.php.net/releases/8.4/en.php"><img src="https://img.shields.io/badge/PHP-8.4%2B-777bb4?style=flat-square&logo=php&logoColor=white" alt="PHP 8.4 ou mais recente"></a>
</p>

<p align="center">
  Cliente HTTP assíncrono para PHP, baseado em Fibers, streams não bloqueantes e <code>omegaalfa/async-loop</code>.
</p>

<p align="center">
  <a href="#instalação">Instalar</a> ·
  <a href="#início-rápido">Começar</a> ·
  <a href="docs/USE_CASES.pt-BR.md">Casos de uso</a> ·
  <a href="#api-em-uma-visão">API</a> ·
  <a href="#testes-e-desenvolvimento">Desenvolvimento</a>
</p>

<p align="center">
  <a href="README.md" lang="en">English</a> ·
  <a href="README.pt-BR.md" lang="pt-BR">Português (Brasil)</a>
</p>

O inglês é o idioma oficial deste projeto. Esta é a tradução completa em
português brasileiro; consulte a [versão em inglês](README.md).

## O que é

`omegaalfa/http-client` fornece uma API HTTP assíncrona e fluente para PHP 8.4+.
Cada requisição retorna uma `Task`; a aplicação pode aguardar uma operação,
combinar várias tarefas ou consumir a resposta enquanto os bytes chegam.

O transporte padrão usa TCP/TLS não bloqueante sobre streams PHP. O agendamento
cooperativo é fornecido por [`omegaalfa/async-loop`](https://github.com/omegaalfa/async-loop),
uma dependência separada deste pacote.

### Capacidades verificadas no código

- métodos HTTP `GET`, `HEAD`, `POST`, `PUT`, `PATCH`, `DELETE` e `request()`;
- query string, headers, JSON, `application/x-www-form-urlencoded` e multipart;
- cookies com `CookieJar` e validação baseada em Public Suffix List;
- autenticação Bearer e Basic, proxy HTTP e túnel HTTPS via CONNECT;
- redirects relativos conforme RFC 3986, com remoção de credenciais entre origens;
- retries configuráveis para métodos idempotentes, timeout e respostas 5xx;
- pool opcional de conexões keep-alive por origem;
- respostas materializadas, streaming incremental e Server-Sent Events;
- transporte injetável e `MockTransport` para testes sem rede.

## Instalação

Requisitos: PHP `>= 8.4`, `ext-intl`, `ext-sockets` e `ext-openssl`. O suporte
a respostas gzip requer `ext-zlib`; quando a extensão não está disponível, uma
resposta gzip falha explicitamente em vez de ser tratada como texto normal.

```bash
composer require omegaalfa/http-client
```

O Composer instala também `omegaalfa/async-loop` e
`jeremykendall/php-domain-parser`.

## Início rápido

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Omegaalfa\HttpClient\Http\AsyncHttpClient;
use function Omegaalfa\HttpClient\Http\await;

$client = new AsyncHttpClient();
$response = await($client->get('https://jsonplaceholder.typicode.com/todos/1'));

echo $response->status() . PHP_EOL;
print_r($response->json());
```

Respostas HTTP `4xx` e `5xx` continuam sendo respostas normais. Falhas de
conexão, timeout, protocolo ou parsing lançam exceções do domínio.

## Modelo de execução

```mermaid
flowchart LR
    A[AsyncHttpClient] --> B[Task]
    B --> C[SocketTransport]
    C --> D[TCP / TLS non-blocking]
    D --> E[Omegaalfa Loop]
    E -->|Fiber suspende até I/O| C
    C --> F[Response]
    C --> G[StreamResponse / SseStream]
```

O código PHP continua em um único processo e não executa CPU em paralelo. A
concorrência é útil quando várias operações passam tempo aguardando rede ou
timers. Fora de uma `Task`, `await()` conduz o loop até a operação terminar;
dentro de uma `Task`, ele suspende apenas a Fiber atual.

## Uso comum

### Configuração fluente

Cada método `with*()` devolve um novo `AsyncHttpClient`; a configuração original
permanece inalterada.

```php
$client = (new AsyncHttpClient())
    ->withBaseUrl('https://api.example.com/v1/')
    ->withUserAgent('MeuSistema/2.3')
    ->withHeader('X-Request-Source', 'api')
    ->withBearerToken($token)
    ->withRetries(2)
    ->withRetryDelay(150)
    ->withExponentialBackoff()
    ->withFollowRedirects(3)
    ->withKeepAlive();

$response = await($client->get('users', ['active' => true]));
```

### JSON e formulário

Arrays de corpo são serializados como JSON por padrão. Para formulário URL
encoded, defina o `Content-Type` explicitamente.

```php
$created = await($client->post('/users', [
    'name' => 'Ada Lovelace',
    'role' => 'admin',
]));

$form = await($client->post(
    '/oauth/token',
    ['grant_type' => 'client_credentials'],
    ['Content-Type' => 'application/x-www-form-urlencoded']
));
```

### Multipart

```php
use Omegaalfa\HttpClient\Http\MultipartBuilder;

$form = MultipartBuilder::make()
    ->field('title', 'Relatório')
    ->file('document', __DIR__ . '/report.pdf', 'report.pdf', 'application/pdf');

$response = await($client->post('/documents', multipart: $form));
```

## Concorrência

Crie as Tasks antes de aguardá-las para que avancem de forma cooperativa.

```php
use function Omegaalfa\HttpClient\Http\awaitAll;

$responses = awaitAll([
    'profile' => $client->get('/profile'),
    'orders' => $client->get('/orders'),
    'recommendations' => $client->get('/recommendations'),
]);

echo $responses['profile']->status();
```

`awaitAll()` preserva as chaves, aguarda as tarefas e propaga a primeira falha
na ordem de entrada. `awaitSettled()` coleta estados sem interromper o grupo.
`awaitAny()` devolve a chave e o valor do primeiro resultado assentado; `race()`
devolve apenas o valor vencedor. Tarefas perdedoras não são canceladas
automaticamente.

```php
use function Omegaalfa\HttpClient\Http\{awaitAny, awaitSettled, race};

$winner = awaitAny([
    'cache' => $client->get('/cache'),
    'origin' => $client->get('/origin'),
]);

$results = awaitSettled([
    'primary' => $client->get('/primary'),
    'fallback' => $client->get('/fallback'),
]);
```

O cliente também expõe `concurrent()`, `parallel()`, `awaitAny()`, `race()` e
`settled()` como métodos que retornam uma `Task`.

## Streaming e SSE

Use streaming quando o corpo for grande ou quando o processamento puder começar
antes do fim da resposta.

```php
use function Omegaalfa\HttpClient\Http\await;

$stream = await($client->streamGet('https://example.com/archive.bin'));

$handle = fopen(__DIR__ . '/archive.bin', 'wb');
try {
    while (($chunk = $stream->readChunk()) !== null) {
        fwrite($handle, $chunk);
    }
} finally {
    fclose($handle);
    $stream->close();
}
```

`StreamResponse::readChunk()` devolve uma string ou `null` no fim. `consume()`
materializa o restante do stream. Se a resposta for abandonada antes do fim,
chame `close()` para liberar o socket. `Content-Encoding: gzip` é descomprimido
incrementalmente também no streaming; payloads inválidos ou truncados geram
`ConnectionException`. A saída descomprimida é limitada por padrão a 64 MiB e
pode ser ajustada com `RequestOptions::withMaxDecompressedBytes()`.

As respostas também são limitadas por padrão a 64 MiB de dados codificados.
Use `RequestOptions::withMaxResponseBytes()` para escolher um limite por
requisição. Respostas chunked rejeitam linhas de tamanho acima de 1 KiB, chunks
acima de 16 MiB, linhas de trailer acima de 8 KiB ou mais de 100 trailers.
Esses limites valem para respostas materializadas e em streaming; framing
inválido, truncamento, falhas de CRC, membros gzip concatenados, dados
residuais gzip e estouro do limite de descompressão fecham a conexão e geram
`ConnectionException`.

Parâmetros de query são posicionados antes de qualquer fragmento da URL;
fragmentos nunca são enviados no request-target HTTP. O cliente controla o
framing da requisição, portanto rejeita o header `Transfer-Encoding` fornecido
por quem chama para impedir requests ambíguos com
`Transfer-Encoding`/`Content-Length`.

Para SSE:

```php
$events = await($client->streamSseGet('https://example.com/events'));

try {
    foreach ($events as $event) {
        echo $event->data() . PHP_EOL;
        if ($event->done()) {
            break;
        }
    }
} finally {
    $events->close();
}
```

`requireDone: true` exige que o detector configurado reconheça o fim do fluxo.
Para marcadores como `data: [DONE]`, use
`AsyncHttpClient::doneMarkerCompletionDetector()`.
Os terminadores de linha SSE podem ser `LF`, `CRLF` ou `CR`; use a função
`await()` do pacote para observar a `Task` e relançar sua falha original.

## API em uma visão

### Métodos HTTP

| Grupo | Métodos |
| --- | --- |
| Resposta completa | `get`, `head`, `post`, `put`, `patch`, `delete`, `request` |
| Streaming | `streamGet`, `streamPost`, `streamPut`, `streamPatch`, `streamDelete`, `streamRequest` |
| SSE | `streamSseGet`, `streamSsePost`, `streamSseRequest` |
| Concorrência | `concurrent`, `parallel`, `awaitAny`, `race`, `settled` |

Todos os métodos HTTP retornam `Omegaalfa\Loop\Task`.

### Opções fluentes

| Área | Métodos |
| --- | --- |
| URL e headers | `withBaseUrl`, `withHeader`, `withHeaders`, `withUserAgent` |
| Cookies e auth | `withCookie`, `withCookies`, `withBearerToken`, `withBasicAuth` |
| Payload | `withJson`, `withCompression` |
| Rede | `withProxy`, `withVerifySSL`, `withKeepAlive` |
| Retry | `withRetries`, `withRetryDelay`, `withExponentialBackoff` |
| Redirects | `withFollowRedirects`, `withAllowInsecureRedirects`, `withSensitiveHeaders` |
| Timeout | `withTimeout`, `connectTimeout`, `readTimeout`, `writeTimeout`, `totalTimeout` |

Padrões relevantes: retries desativados, TLS verificado, keep-alive e compressão
desativados, até três redirects, timeout de conexão de 10 s, leitura de 30 s,
escrita de 30 s e operação total de 60 s.

Os atrasos de retry usam `RetryJitter::None` por padrão, preservando o atraso
fixo ou exponencial configurado. Use `RetryJitter::Full` para um atraso aleatório
entre `0` e o limite calculado, ou `RetryJitter::Equal` para um atraso entre a
metade do limite e o próprio limite. O limite é `retryDelayMs` ou
`retryDelayMs * 2^(tentativa-1)` quando o backoff exponencial está ativo.

O suporte a `Retry-After` é opcional com `withRespectRetryAfter()`. Para
respostas que já participam da política de retry, atualmente `503`, valores
inteiros são interpretados como segundos e valores IMF-fixdate como datas HTTP.
O atraso é limitado por `withMaxRetryAfterMs()` e pelo deadline total da
requisição. Valores inválidos usam o cálculo normal de jitter/backoff, e o
jitter não é aplicado a uma instrução `Retry-After` válida. `429` não é retentado
pela política existente.

Valores negativos passados a `withRetries()`, `withRetryDelay()` ou
`withFollowRedirects()` são atualmente normalizados para `0`. Esse clamp está
descontinuado: uma versão major futura lançará `InvalidArgumentException` para
valores negativos. Use explicitamente zero ou um valor positivo.

### Resposta materializada

`Response` oferece `status()`, `headers()`, `body()`, `text()`, `json()`,
`successful()`, `failed()`, `redirected()`, `cookies()` e `save($path)`.

### Componentes de suporte

- `Headers`: coleção case-insensitive com múltiplos valores;
- `RequestOptions`: configuração da requisição; os métodos `with*()` retornam
  cópias, mas suas propriedades públicas continuam mutáveis por compatibilidade
  retroativa e não devem ser alteradas após a construção;
- `MultipartBuilder`: campos e arquivos multipart;
- `TransportInterface`: fronteira de transporte injetável;
- `SocketTransport`: TCP/TLS, proxy, redirects e framing HTTP/1.1;
- `ConnectionPool`: conexões ociosas reutilizáveis;
- `Testing\MockTransport`: respostas enfileiradas e inspeção de requests;
- `CookieJar`: armazenamento, seleção e validação de cookies;
- `HttpException`, `ConnectionException` e `TimeoutException`: erros do domínio.

Para obter um contexto seguro para logs, use `HttpException::safeContext()`:

```php
try {
    $response = await($client->get('/account'));
} catch (HttpException $exception) {
    error_log((string) json_encode($exception->safeContext(), JSON_THROW_ON_ERROR));
}
```

O contexto inclui metadados da requisição, status, tamanho do corpo e headers,
redigindo `Authorization`, `Proxy-Authorization`, `Cookie`, `Set-Cookie`,
`X-Api-Key` e headers sensíveis configurados. Os corpos da requisição e da
resposta nunca são incluídos. `request()` e `response()` continuam retornando os
objetos completos; não serialize esses acessores em logs.

## Segurança e limites conhecidos

- TLS verifica certificado e hostname por padrão; mantenha essa opção ativa em produção.
- Redirects entre origens removem `Authorization`, `Proxy-Authorization`, `Cookie` e headers sensíveis configurados.
- Proxies HTTP aceitam credenciais na URL, como `http://user:password@proxy:8080`; elas são enviadas somente ao proxy.
- Redirect HTTPS → HTTP é bloqueado por padrão.
- Framing HTTP é validado estritamente; headers excedendo 64 KiB ou 100 linhas são rejeitados.
- Linhas SSE têm limite de 64 KiB e eventos incompletos no EOF são descartados.
- Retries automáticos cobrem falhas de conexão, timeout e 5xx somente em GET, HEAD, OPTIONS, PUT e DELETE.
- A consulta DNS é síncrona e pode bloquear durante uma resolução lenta.
- O cliente não implementa proteção anti-SSRF; valide URLs e redirects fornecidos por usuários na aplicação.
- Não há suporte nativo a HTTP/2, HTTP/3 ou WebSocket.
- A descompressão gzip incremental possui limite de saída configurável para
  evitar crescimento ilimitado causado por payloads altamente comprimidos.
- O snapshot da Public Suffix List em `resources/public_suffix_list.dat` precisa ser atualizado periodicamente.

## Benchmarks

Os números abaixo são registros históricos do [`BENCHMARK_REPORT.pt-BR.md`](BENCHMARK_REPORT.pt-BR.md),
obtidos em servidor local, PHP 8.5.4, sem JIT. Não são uma promessa de desempenho
em rede real e não devem ser comparados sem repetir a metodologia.

| Cenário | RPS | P95 |
| --- | ---: | ---: |
| Serial pequeno | 1.460,52 | 0,7690 ms |
| Batch pequeno | 1.941,89 | 14,6116 ms/lote |
| Latência de 10 ms | 91,71 | 11,0926 ms |
| Payload de 100 KB | 1.222,69 | 0,9725 ms |
| Endpoint lento de 150 ms | 6,61 | 151,4904 ms |
| Batch com latência | 767,66 | 32,9323 ms/lote |
| TLS direto local | 461,36 | 2,4054 ms |
| TLS via CONNECT | 364,23 | 3,2265 ms |

O relatório registra também uma regressão histórica no cenário “Batch com latência”
após a separação do loop. Para conclusões atuais, repita o benchmark em condições
controladas e compare medianas, P95/P99 e memória.

## Testes e desenvolvimento

```bash
composer install
composer test
composer quality
composer quality:mutation
```

Comandos úteis:

```bash
composer test-coverage
composer test-verbose
composer test-filter -- NomeDoTeste
composer test-stop-on-failure
```

`composer quality:mutation` usa Infection e falha se o MSI ou o Covered MSI
ficar abaixo de 90%; requer `pcov` ou `xdebug`. O CI executa os gates definidos em
`.github/workflows/`.

Para testar consumidores sem abrir rede, injete `Testing\MockTransport`:

```php
use Omegaalfa\HttpClient\Http\AsyncHttpClient;
use Omegaalfa\HttpClient\Http\Headers;
use Omegaalfa\HttpClient\Http\Response;
use Omegaalfa\HttpClient\Http\Testing\MockTransport;
use function Omegaalfa\HttpClient\Http\await;

$transport = new MockTransport([
    new Response(200, new Headers(), '{"ok":true}'),
]);

$client = new AsyncHttpClient(transport: $transport);
$response = await($client->get('https://api.example.test/status'));
```

Consulte [`docs/USE_CASES.pt-BR.md`](docs/USE_CASES.pt-BR.md) para fluxos detalhados e
[`BENCHMARK_REPORT.pt-BR.md`](BENCHMARK_REPORT.pt-BR.md) para a metodologia completa.
Para relatar vulnerabilidades, consulte a [política de segurança](SECURITY.pt-BR.md).
Para orientações de contribuição, consulte [como contribuir](CONTRIBUTING.pt-BR.md).

## Licença

MIT. O arquivo de Public Suffix List distribuído em
`resources/public_suffix_list.dat` possui licença Mozilla Public License 2.0;
consulte o cabeçalho do arquivo para os termos aplicáveis.
