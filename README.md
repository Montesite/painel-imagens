# Estúdio · fotos de produto para eGestor

Painel interno que gera fotos de catálogo para os produtos de uma loja no **eGestor** usando IA (OpenAI Images) e envia as aprovadas de volta ao eGestor.

- **Produtos:** cole o token da API do eGestor do cliente e puxe todos os produtos (nome + EAN). Selecione e gere em lote, com o custo estimado mostrado antes.
- **Folha de revisão:** as fotos geradas aparecem numa folha de contato. Aprove ou peça para refazer marcando com lápis, cor ou botões. Exclua as que não servem (vão para a lixeira, com desfazer).
- **Melhorar fotos:** pega a foto que o produto já tem no eGestor e recria em qualidade de estúdio, com antes e depois.
- **Enviadas:** histórico do que já foi enviado.

A foto do EAN no Open Food Facts é usada como referência quando existe; sem ela, a imagem é *ilustrativa* (o rótulo pode sair inventado) e aparece marcada assim.

## Requisitos

- PHP 8.1+ com a extensão `curl`
- Chave da API da OpenAI com acesso a modelos de imagem (`gpt-image-2`, `gpt-image-1.5` ou `gpt-image-1-mini`)
- Token pessoal da API do eGestor da loja

Sem framework, sem banco de dados e sem build: `index.html` (tela) + `api.php` (servidor).

## Como rodar

```bash
cp .env.example .env      # preencha OPENAI_API_KEY (e, se quiser, STORE_TOKEN)
php -S 127.0.0.1:8081
```

Abra http://127.0.0.1:8081.

> O servidor embutido do PHP **não** lê o `.htaccess`. Rode-o só em `127.0.0.1`, ou deixe o `.env` na pasta de cima (o `api.php` também procura lá). Em Apache, o `.htaccess` já bloqueia `.env` e `config.php`.

## Como funciona

| Ação (`api.php?acao=`) | O que faz |
|---|---|
| `produtos` | Lista todos os produtos da conta eGestor (paginado) |
| `buscar` | Procura a foto de referência do EAN no Open Food Facts |
| `gerar` | Gera a imagem 1024×1024 na OpenAI (`edits` com referência ou `generations` só pelo nome; `melhorar=1` recria uma foto existente) |
| `marcar` | Grava aprovada / refazer na folha |
| `excluir` / `restaurar` | Move a imagem para `saida/lixeira/` e de volta |
| `enviar` | Envia a imagem ao produto no eGestor (`POST /v1/produtos/{codigo}/fotos`) |
| `historico` | Lista as imagens geradas com seus dados |

As imagens ficam em `saida/` (fora do git), cada uma com um `.json` ao lado com produto, modelo, modo e situação.

### Limitações do eGestor

A API do eGestor **não apaga nem troca fotos**: só adiciona. Ao melhorar a foto de um produto que já tem foto, a nova entra ao lado da antiga, e a antiga precisa ser removida à mão no painel web do eGestor.

## Custo aproximado por imagem (1024×1024)

| Modelo | Rascunho | Média | Alta |
|---|---|---|---|
| gpt-image-1-mini | US$ 0,005 | US$ 0,011 | US$ 0,036 |
| gpt-image-1.5 | US$ 0,009 | US$ 0,034 | US$ 0,133 |
| gpt-image-2 | US$ 0,006 | US$ 0,053 | US$ 0,211 |

Valores de referência; confira a tabela atual da OpenAI.

A pasta `exemplos/` guarda os protótipos de layout usados para escolher o visual (as imagens de exemplo não estão no repositório).
