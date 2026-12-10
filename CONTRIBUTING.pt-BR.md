# Como contribuir

[English (oficial)](CONTRIBUTING.md) · Português brasileiro

## Idioma e documentação

Inglês é o idioma oficial e padrão da documentação e das contribuições do
repositório. Os guias públicos possuem versões completas em português brasileiro
com sufixo `.pt-BR.md`. Atualize as duas versões quando alterar um contrato
documentado. Preserve a correspondência de exemplos, assinaturas, métricas e
referências técnicas. Mantenha `CHANGELOG.md` somente em inglês. Os relatórios
internos de auditoria permanecem locais no diretório ignorado `docs/audit/`.

## Ambiente de desenvolvimento

Use PHP 8.4+ com `ext-intl`, `ext-openssl` e `ext-sockets`. Gzip requer
`ext-zlib`; cobertura requer Xdebug ou PCOV. Consulte todos os requisitos de
plataforma de desenvolvimento em `composer.json`. Os requisitos de alterações
e verificação abaixo descrevem os contratos de contribuição.

```bash
composer install
composer quality
composer test-coverage
composer quality:mutation
```

A matriz de testes suportada é PHP 8.4, 8.5 e 8.6. Sintaxe nova de produção
precisa continuar compatível com PHP 8.4. O loop é fornecido por
`omegaalfa/async-loop`; não o recrie nem modifique `vendor/`.

## Alterações e verificação

Mantenha patches focados. Reproduza defeitos comportamentais com teste local
determinístico antes de corrigi-los. Preserve nomes de parâmetros públicos,
contratos de exceção, I/O não bloqueante, liberação de recursos e observação de
tarefas. Evite dependência de rede externa ou portas fixas nos testes.

Os gates obrigatórios são PHPStan MAX sem erros em `src/` e `tests/`, PHPUnit
em PHP 8.4/8.5/8.6, cobertura de linhas ≥90% para release (95% permanece como
objetivo de qualidade), MSI e Covered MSI ≥90%, validação/auditoria/plataforma
do Composer, lint e CS Fixer. Investigue explicitamente erros e timeouts de
mutação; não esconda falhas com ignores, exclusões ou baselines de supressão.

Use títulos Conventional Commits, como `fix(http): reject truncated bodies`.
Descreva nas pull requests o comportamento alterado e a validação executada.
Relate vulnerabilidades conforme [SECURITY.pt-BR.md](SECURITY.pt-BR.md).

## Benchmarks

Use a [metodologia de benchmark existente](BENCHMARK_REPORT.pt-BR.md) e
`benchmark.php`. Compare versões de PHP, hardware, servidores, payloads,
warm-up e concorrência equivalentes. Preserve a procedência das medições brutas
e diferencie medições históricas de resultados atuais. Não deduza ganhos de
performance sem evidências comparáveis.
