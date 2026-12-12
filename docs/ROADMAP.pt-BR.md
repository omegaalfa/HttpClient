# Roadmap da Fase 1

[English](ROADMAP.md) | [Português (Brasil)](ROADMAP.pt-BR.md)

A Fase 1 altera apenas a configuração de qualidade, a infraestrutura de auditoria e a
documentação. O comportamento de produção não é corrigido antes da aprovação.

## P0 — bloqueadores de release

1. Decidir e implementar o contrato de `Content-Encoding` em streaming; adicionar um
   teste de regressão de gzip que cubra os bytes iniciais e fragmentados.
2. Executar uma instalação limpa do Composer e a suíte completa de sockets/TLS/proxy no PHP
   8.4, 8.5 e 8.6.

### Critérios de aceitação de P0

- Um teste de regressão comprova que respostas gzip materializadas e em streaming expõem
  os mesmos bytes descomprimidos para corpos lidos de uma só vez e em fragmentos.
- `composer install` em um diretório vazio é concluído sem modificar o código-fonte
  do pacote, e o PHPUnit informa zero falhas/erros nas três versões do PHP.
- A CI final registra um job bem-sucedido no PHP 8.4; a indisponibilidade local não é
  aceita como evidência de compatibilidade.

## P1 — gates de qualidade

1. Reduzir os erros do PHPStan MAX em `src/` e `tests/` sem ignorá-los ou
   suprimi-los com baseline.
2. Manter a cobertura de linhas com valor semântico igual ou superior ao gate de release de 90%,
   priorizando falhas de transporte, streaming, redirects, pooling e
   cancelamento. O objetivo de qualidade futuro permanece em 95%.
3. Manter MSI e Covered MSI iguais ou superiores a 90%; investigar erros,
   timeouts e survivors do Infection em vez de enfraquecer testes ou mutadores.
4. Manter as verificações de validação, auditoria e plataforma do Composer, lint e CS Fixer obrigatórias na CI.

### Critérios de aceitação de P1

- O PHPStan MAX informa zero diagnósticos tanto em `src/` quanto em `tests/`, sem
  introduzir regras de ignorar, arquivo de baseline ou exclusão de caminhos para obter o resultado.
- A cobertura de linhas do PHPUnit é de pelo menos 90% usando o comando de cobertura do projeto, e
  o relatório inclui os caminhos de transporte, streaming, redirect, pooling e cancelamento.
  A cobertura ≥95% permanece como objetivo de qualidade futuro.
- O Infection termina com código zero, MSI global ≥90% e Covered MSI ≥90%; todos os erros e
  timeouts são eliminados ou têm uma explicação aprovada e reproduzível.
- As verificações de validação, auditoria e plataforma do Composer, lint e CS Fixer terminam, cada uma, com código zero na CI.

## Critérios de prontidão para release

A decisão de release é `READY` somente quando o gate de release acima está verde no
PHP 8.4, 8.5 e 8.6, as verificações obrigatórias do Composer passam e a execução completa
do Infection não tem erros ou timeouts sem triagem. Survivors de mutação podem permanecer
somente quando seu comportamento e risco residual estão registrados; MSI e Covered MSI
ainda devem ser de pelo menos 90%. O objetivo de cobertura de 95% é acompanhado separadamente
do gate mínimo de release.

## P2 — segurança e resiliência

Manter as fixtures de IPv4/IPv6, proxy CONNECT, política de redirects e retenção
de recursos. Documentar a política de destino contra SSRF como responsabilidade
da aplicação.

### Critérios de aceitação de P2

- Os testes de IPv4, IPv6, proxy HTTP, proxy CONNECT, política de credenciais em redirects e retenção
  de recursos passam de forma determinística, sem acesso à rede externa.
- A revisão de segurança não registra CRLF, ambiguidade de framing, downgrade de TLS
  ou vazamento de credenciais entre origens reproduzíveis nos casos cobertos.

## P3 — desempenho

Executar o protocolo reproduzível de benchmark do [relatório de benchmark](../BENCHMARK_REPORT.pt-BR.md)
e publicar apenas medições capturadas sob condições equivalentes.

### Critérios de aceitação de P3

- Os benchmarks são executados no PHP 8.4, 8.5 e 8.6 com o mesmo servidor, payloads,
  aquecimento, concorrência e condições de rede.
- Cada relatório inclui mediana, p95, p99, throughput, pico de memória, reutilização
  de conexões e taxa de erro para os modos materializado, streaming e keep-alive.
- Nenhuma afirmação de desempenho é publicada sem que o comando exato, o ambiente e
  o conjunto de dados sejam reproduzíveis por outro mantenedor.

## Compatibilidade futura da versão 2.0

- Reavaliar a mutabilidade de `RequestOptions` e introduzir um contrato de
  imutabilidade profunda ou compatível com `readonly` somente com um plano
  explícito de migração. Até lá, as propriedades públicas permanecem mutáveis
  por compatibilidade retroativa.
- Substituir, na próxima versão major, o clamp silencioso de valores negativos
  em `withRetries()`, `withRetryDelay()` e `withFollowRedirects()` por
  `InvalidArgumentException`. O critério de aceitação exige testes que verifiquem
  a exceção e uma entrada correspondente de quebra de compatibilidade no
  `CHANGELOG.md`.
