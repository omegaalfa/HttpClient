# Instruções de engenharia — omegaalfa/http-client

[English](AGENTS.md) | [Português (Brasil)](AGENTS.pt-BR.md)

Estas regras descrevem os contratos reais desta biblioteca. Elas existem para
preservar a separação entre o cliente HTTP e o loop externo e para impedir que
uma correção de qualidade altere silenciosamente a semântica pública.

## Escopo e compatibilidade

- O pacote é `omegaalfa/http-client` e declara PHP `^8.4`.
- Todo código de produção deve continuar analisável e executável em PHP 8.4;
  recursos exclusivos de PHP 8.5 ou 8.6 não podem entrar em arquivos carregados
  pelo pacote sem uma decisão explícita de compatibilidade.
- Recursos modernos permitidos quando melhorarem um contrato existente incluem
  tipos union/intersection, propriedades `readonly`, `final`, `Fiber` apenas via
  integração do loop e APIs monotônicas como `hrtime()`.
- Não usar property hooks, pipe operator, APIs de URI de PHP 8.5 ou APIs de I/O
  de PHP 8.6 como se fossem compatíveis com a versão mínima.
- `ext-openssl` e `ext-sockets` são requisitos de produção. Não transformar
  extensões opcionais em requisitos sem alterar a decisão de distribuição e a
  documentação.

## Arquitetura e API pública

- `AsyncHttpClient` é a fachada pública. Seus métodos HTTP e métodos de stream
  retornam `Omegaalfa\\Loop\\Task`, fornecido por
  `omegaalfa/async-loop`; não recriar `Loop`, `Task` ou funções do loop neste
  repositório.
- `SocketTransport` implementa `TransportInterface` para TCP/TLS, proxy HTTP e
  CONNECT, redirects, retries, framing e pool. `MockTransport` é a costura de
  testes, não um segundo transporte de produção.
- `Request`, `RequestOptions`, `Headers`, `Response`, `StreamResponse`,
  `CookieJar`, `MultipartBuilder` e `ConnectionPool` são contratos observáveis.
  Preservar tipos, exceções, ordem de execução, nomes de parâmetros públicos e
  comportamento de cópia/clonagem.
- Não adicionar aliases ou compatibilidade para APIs removidas sem uma decisão
  de migração documentada. A dependência oficial do loop é
  `omegaalfa/async-loop` com namespace `Omegaalfa\\Loop`.
- Evitar estado global novo. Opções devem ser clonadas quando a API existente
  promete uma variante, e headers/cookies não devem vazar entre instâncias.

## Fibers, loop e concorrência

- Fibers fornecem suspensão cooperativa; não são paralelismo de CPU. O cliente
  deve aguardar disponibilidade de socket pelo loop, nunca bloquear a Fiber com
  `sleep()`, polling ocupado ou leitura indefinida.
- Use apenas as operações públicas de `omegaalfa/async-loop` já consumidas pelo
  código: `Loop`, `Task`, canais e espera de leitura/escrita. Validar falhas de
  tarefas com `await`, `awaitAll`, `awaitAny`, `race` ou `awaitSettled`.
- Toda `Task` criada para uma operação pública deve ser observada, aguardada ou
  cancelada conforme o contrato. Não esconder falhas assíncronas, não descartar
  tarefas perdedoras sem verificar sua política de erro e não chamar APIs
  internas do pacote do loop.
- Concorrência deve manter as chaves e a ordem prometidas por `awaitAll`; `race`
  e `awaitAny` devem documentar que tarefas perdedoras não são automaticamente
  canceladas, salvo mudança explícita de contrato.

## I/O, sockets e TLS

- Sockets devem permanecer não bloqueantes depois da abertura. Leituras e
  escritas parciais são normais: repetir até progresso, EOF ou erro, respeitando
  deadlines monotônicos.
- Manter separados timeout de conexão, leitura, escrita e total. Retries e
  redirects devem consumir o mesmo deadline total e nunca reiniciar uma janela
  ilimitada.
- TLS deve verificar peer e hostname por padrão. Qualquer opção insegura deve ser
  explícita, testada e documentada; não desabilitar verificação para facilitar
  fixtures.
- Proxy HTTP e túnel CONNECT precisam validar a resposta do proxy antes de
  iniciar TLS ou enviar dados da requisição. Não incluir credenciais de origem em
  outro destino.

## HTTP framing, parsing e streaming

- Rejeitar caracteres de controle em método, request-target, nomes e valores de
  headers. Nunca concatenar entrada não validada em uma linha HTTP.
- Preservar a rejeição de framing ambíguo: `Content-Length` conflitante,
  `Content-Length` combinado indevidamente com `Transfer-Encoding`, chunk size
  inválido, corpo truncado e excesso de headers.
- `ChunkedDecoder` deve permanecer incremental e validar trailers/fronteiras sem
  materializar uma resposta arbitrariamente grande.
- `Response` materializa o corpo; `StreamResponse` entrega partes e fecha ou
  devolve ao pool apenas quando o corpo foi consumido com sucesso.
- A negociação e a decodificação de `Content-Encoding` devem ser consistentes
  entre resposta materializada e streaming. Gzip é decodificado incrementalmente
  com limite configurável de saída (`RequestOptions::withMaxDecompressedBytes()`);
  payloads inválidos, truncados ou acima do limite devem falhar e fechar o
  recurso.
- Multipart deve escrever em segmentos e validar caminhos/metadata sem executar
  comandos ou confiar em nomes de arquivo como entrada segura.

## Pool, keep-alive e recursos

- Reutilizar sockets apenas com chave que diferencie origem, porta, proxy e
  política TLS. Nunca misturar conexão segura/insegura ou destinos distintos.
- `keepAlive` é opt-in. Ao detectar `Connection: close`, erro, timeout, corpo
  incompleto ou cancelamento, fechar o socket e removê-lo do pool.
- `StreamResponse::close()` e `__destruct()` devem ser idempotentes. Não manter
  recursos, arquivos multipart, sockets ou tarefas após a conclusão/cancelamento.
- Testes de pool devem verificar reuso, descarte, EOF remoto, exceções e
  contagem de recursos; não depender de um servidor externo.

## Segurança e imutabilidade

- O cliente é uma biblioteca geral e não fornece allowlist SSRF por padrão.
  Consumidores que aceitam URLs externas devem aplicar política de destino,
  resolução/IP e revalidação de redirects.
- Redirect HTTPS→HTTP permanece bloqueado por padrão. Ao mudar de origem,
  remover Authorization, proxy authorization, Cookie e headers sensíveis
  configurados.
- Não usar `@` para esconder falhas novas. Exceções devem manter causa quando
  isso fizer parte do diagnóstico; não expor segredos em mensagens/logs.
- Preferir objetos imutáveis ou clonados para opções e headers. `readonly` não
  torna estruturas internas profundamente imutáveis; revisar aliases de arrays,
  streams e objetos antes de declarar isolamento.

## Testes e evidência

- Testes devem ser determinísticos, locais e independentes de internet, DNS
  externo ou portas fixas. Usar fixtures locais para HTTP, HTTPS e CONNECT.
- Toda correção de framing, timeout, cancelamento, pool, redirect, cookie,
  compressão ou concorrência precisa de teste de regressão mínimo e de borda.
- Não suprimir PHPStan, PHPUnit, Infection ou CS Fixer. Não criar baseline para
  transformar dívida conhecida em sucesso; corrigir a causa raiz.
- Mutation testing deve usar `--min-msi=90` e `--min-covered-msi=90`. Survivors,
  erros e timeouts precisam de triagem explícita.
- Benchmarks devem usar `hrtime()`, warm-up, múltiplas amostras, mediana/p95/p99,
  memória, throughput, reutilização de conexão e taxa de erro. Comparações só
  são válidas com mesmo PHP, hardware, servidor, payload e concorrência.

## Quality gates e conclusão

Uma mudança só está pronta quando todos os gates aplicáveis passam:

- Para release, PHPUnit e cobertura de linhas ≥90%. A meta de qualidade futura
  continua sendo ≥95%; ela não deve ser alcançada por exclusões ou testes sem
  valor semântico.
- MSI global e Covered MSI ≥90%.
- PHPStan `level: max` sem diagnósticos em `src/` e `tests/`.
- `composer validate --strict`, `composer audit`, `composer check-platform-reqs`,
  lint e CS Fixer com exit code zero.
- Matriz CI verde em PHP 8.4, 8.5 e 8.6.
- O Docker usado para cada versão deve conter as extensões obrigatórias e ser
  reproduzível; a imagem PHP 8.5 do projeto faz parte dessa verificação.
- Testes de TLS, proxy, framing, streaming, pool, cancelamento e redirects
  reproduzem os contratos documentados.
- Erros e timeouts do Infection precisam de triagem individual. Um relatório de
  mutação com esses diagnósticos não é `READY` enquanto não houver causa
  reproduzível, decisão aprovada e risco residual documentado.
- Documentação, changelog e roadmap descrevem qualquer mudança de contrato.

Durante uma fase de auditoria, registrar a baseline antes de editar configuração
e não corrigir produção antes da aprovação do roadmap correspondente.

## Disciplina de Engenharia (Regras de Karpathy)
1. **Pense antes de programar:** Explicite premissas, aponte casos de borda ou ambiguidades antes de alterar qualquer arquivo.
2. **Mantenha simples:** Escreva o mínimo de código necessário para resolver o problema com clareza, sem abstrações especulativas ou over-engineering.
3. **Mexa apenas no que foi pedido:** Faça alterações cirúrgicas. Não refatore, reformate ou altere trechos não relacionados à tarefa.
4. **Prove que funciona:** Valide cada mudança executando testes, comandos de verificação ou análise estática antes de encerrar.
