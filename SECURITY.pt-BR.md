# Segurança

[English (oficial)](SECURITY.md) · Português brasileiro

## Como relatar uma vulnerabilidade

Envie um relato privado ao contato do mantenedor informado no `composer.json`:
`webdesenvolver.agenda@gmail.com`. Não publique credenciais, chaves privadas,
dados pessoais ou exploits não coordenados em issues públicas.

Inclua a versão do pacote ou commit, versão do PHP e extensões, API afetada,
reprodução local mínima, comportamento esperado e observado e impacto de
segurança. Remova segredos de requisições, respostas e logs. Prefira uma fixture
HTTP/TLS local a um alvo de terceiros.

Não há compromisso atual de prazo de resposta, correção ou calendário de
backports de segurança. Informe a versão exata afetada para permitir a avaliação
pelo mantenedor.

## Contratos de segurança e responsabilidades da aplicação

- PHP 8.4+ é obrigatório. Mantenha atualizadas as dependências e a Public Suffix
  List distribuída em `resources/public_suffix_list.dat`.
- TLS verifica certificados e hostnames por padrão. Desativar a verificação
  precisa ser uma decisão explícita da aplicação.
- Redirects HTTPS→HTTP são bloqueados por padrão. Redirects entre origens removem
  authorization, proxy authorization, cookies e headers sensíveis configurados.
- O framing HTTP rejeita content lengths ambíguos, chunks inválidos e headers
  excessivos. Gzip possui limite padrão de descompressão de 64 MiB, configurável
  por `RequestOptions::withMaxDecompressedBytes()`.
- O cliente não fornece allowlist SSRF. Aplicações que aceitam URLs externas
  precisam validar destinos, IPs resolvidos, proxies e redirects.
- A resolução DNS é síncrona. Fibers não tornam código bloqueante arbitrário
  não bloqueante.
- Feche instâncias abandonadas de `StreamResponse` e `SseStream` para liberar
  sockets.

Consulte a [API e limitações](README.pt-BR.md) e o
[guia de contribuição](CONTRIBUTING.pt-BR.md).
