<?php
declare(strict_types=1);
set_time_limit(300);
date_default_timezone_set('America/Sao_Paulo');
header('Content-Type: application/json; charset=utf-8');

// Configuração vem do .env do projeto (uma pasta acima): STORE_TOKEN e OPENAI_API_KEY
function ler_env(string $arq): array {
    $out = [];
    foreach (@file($arq, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
        if ($l[0] === '#' || !str_contains($l, '=')) continue;
        [$k, $v] = explode('=', $l, 2);
        $out[trim($k)] = trim(trim($v), "\"'");
    }
    return $out;
}
// .env da própria pasta tem prioridade; senão usa o da pasta de cima
$env = ler_env(__DIR__ . '/.env') + ler_env(dirname(__DIR__) . '/.env');
$cfg = [
    'openai_key'  => $env['OPENAI_API_KEY'] ?? '',
    'store_token' => $env['STORE_TOKEN'] ?? '',
    'modelos'     => ['gpt-image-2', 'gpt-image-1.5', 'gpt-image-1-mini'],
];
$saida = __DIR__ . '/saida';

function responder(array $d, int $status = 200): void {
    http_response_code($status);
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function so_digitos(string $s): string { return preg_replace('/\D/', '', $s) ?? ''; }

function ean_valido(string $ean): bool {
    if (!preg_match('/^(\d{8}|\d{12,14})$/', $ean)) return false;
    $d = array_map('intval', str_split($ean));
    $check = array_pop($d);
    $soma = 0;
    foreach (array_reverse($d) as $i => $n) $soma += $n * ($i % 2 === 0 ? 3 : 1);
    return (10 - $soma % 10) % 10 === $check;
}

function http_get(string $url, int $timeout = 20): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_USERAGENT => 'PainelImagensProduto/1.0',
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    return [$code, $body === false ? '' : $body, $type];
}

function openai(string $endpoint, array $campos, bool $multipart, string $key): array {
    $ch = curl_init('https://api.openai.com/v1/images/' . $endpoint);
    $headers = ['Authorization: Bearer ' . $key];
    if (!$multipart) {
        $headers[] = 'Content-Type: application/json';
        $campos = json_encode($campos, JSON_UNESCAPED_UNICODE);
    }
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $campos,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 240,
    ]);
    $body = curl_exec($ch);
    $erro = curl_error($ch);
    curl_close($ch);
    if ($body === false) return ['erro' => 'Falha de conexão com a OpenAI: ' . $erro];
    $d = json_decode($body, true);
    if (!is_array($d)) return ['erro' => 'Resposta inesperada da OpenAI.'];
    if (isset($d['error'])) return ['erro' => 'OpenAI: ' . ($d['error']['message'] ?? 'erro desconhecido')];
    $b64 = $d['data'][0]['b64_json'] ?? null;
    if (!$b64) return ['erro' => 'A OpenAI não retornou imagem.'];
    return ['png' => base64_decode($b64), 'usage' => $d['usage'] ?? null];
}

/* ---------- eGestor ---------- */
const EG = 'https://api.egestor.com.br/api';

function eg_token(array $cfg): string {
    if ($cfg['store_token'] === '') responder(['erro' => 'Informe o token da API do eGestor.'], 400);
    $cache = sys_get_temp_dir() . '/painel-eg-' . md5($cfg['store_token']) . '.json';
    $c = json_decode((string) @file_get_contents($cache), true);
    if (is_array($c) && ($c['exp'] ?? 0) > time() + 60) return $c['at'];
    $ch = curl_init(EG . '/oauth/access_token');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['grant_type' => 'personal', 'personal_token' => $cfg['store_token']]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
    ]);
    $d = json_decode((string) curl_exec($ch), true);
    curl_close($ch);
    if (empty($d['access_token'])) responder(['erro' => 'O eGestor recusou esse token. Confira se copiou o token pessoal da API inteiro.'], 401);
    file_put_contents($cache, json_encode(['at' => $d['access_token'], 'exp' => time() + (int) ($d['expires_in'] ?? 900)]));
    @chmod($cache, 0600);
    return $d['access_token'];
}

function eg(array $cfg, string $metodo, string $caminho, $campos = null): array {
    $ch = curl_init(EG . '/v1' . $caminho);
    $h = ['Authorization: Bearer ' . eg_token($cfg)];
    $op = [CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120];
    if ($campos !== null) $op[CURLOPT_POSTFIELDS] = $campos; // array com CURLFile => multipart
    $op[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $op);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, json_decode((string) $body, true), (string) $body];
}

// Metadados de cada imagem gerada ficam em saida/<arquivo>.json
function meta_ler(string $saida, string $arq): array {
    return json_decode((string) @file_get_contents("$saida/$arq.json"), true) ?: [];
}
function meta_gravar(string $saida, string $arq, array $m): void {
    file_put_contents("$saida/$arq.json", json_encode($m, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}

$acao = $_GET['acao'] ?? $_POST['acao'] ?? '';

// Token da conta eGestor do cliente: vem do painel; se vazio, usa o STORE_TOKEN do .env
$tokenCliente = trim((string) ($_POST['token'] ?? ''));
if ($tokenCliente !== '') {
    if (!preg_match('/^[A-Za-z0-9._+\/=-]{10,2000}$/', $tokenCliente)) responder(['erro' => 'Token do eGestor em formato inválido.'], 400);
    $cfg['store_token'] = $tokenCliente;
}

/* ---------- Produtos do cliente (eGestor) ---------- */
if ($acao === 'produtos') {
    $itens = [];
    for ($pag = 1; $pag <= 200; $pag++) {
        [$code, $d] = eg($cfg, 'GET', '/produtos?page=' . $pag);
        if ($code === 429) { sleep(2); [$code, $d] = eg($cfg, 'GET', '/produtos?page=' . $pag); }
        if ($code !== 200 || !is_array($d)) responder(['erro' => "eGestor respondeu $code ao listar produtos."], 502);
        foreach ($d['data'] ?? [] as $p) {
            if (($p['tipoProduto'] ?? 'produto') !== 'produto') continue;
            $itens[] = [
                'codigo' => $p['codigo'],
                'nome'   => $p['descricao'] ?? '',
                'ean'    => so_digitos((string) ($p['refEanGtin'] ?? '')),
                'fotos'  => count($p['listaImagens'] ?? []),
                'foto'   => $p['listaImagens'][0]['foto']['link'] ?? null,
                'thumb'  => $p['listaImagens'][0]['thumb']['link'] ?? ($p['listaImagens'][0]['foto']['link'] ?? null),
                'fotosLista' => array_values(array_filter(array_map(fn($f) => $f['foto']['link'] ?? null, $p['listaImagens'] ?? []))),
            ];
        }
        if (($d['current_page'] ?? 1) >= ($d['last_page'] ?? 1)) break;
    }
    responder(['itens' => $itens]);
}

/* ---------- Enviar imagem gerada ao eGestor ---------- */
if ($acao === 'enviar') {
    $codigo = (int) ($_POST['codigo'] ?? 0);
    $arq = basename((string) ($_POST['arquivo'] ?? ''));
    $forcar = ($_POST['forcar'] ?? '') === '1';
    if ($codigo <= 0) responder(['erro' => 'Produto do eGestor não informado.'], 400);
    if (!preg_match('/^[\w.-]+\.png$/', $arq) || !is_file("$saida/$arq")) responder(['erro' => 'Imagem não encontrada.'], 404);

    // A API não apaga fotos: só envia se o produto ainda não tiver nenhuma (ou se o usuário confirmar)
    [$code, $p] = eg($cfg, 'GET', "/produtos/$codigo");
    if ($code !== 200 || !is_array($p)) responder(['erro' => "Produto $codigo não encontrado no eGestor."], 404);
    $qtd = count($p['listaImagens'] ?? []);
    if ($qtd > 0 && !$forcar) {
        responder(['erro' => "O produto já tem $qtd foto(s) no eGestor. A API não apaga fotos; a nova seria adicionada às existentes.", 'ja_tem_foto' => $qtd], 409);
    }

    [$code, $d, $raw] = eg($cfg, 'POST', "/produtos/$codigo/fotos", ['foto' => new CURLFile("$saida/$arq", 'image/png', $arq)]);
    if ($code < 200 || $code >= 300) responder(['erro' => "eGestor respondeu $code: " . mb_substr($raw, 0, 300)], 502);

    $m = meta_ler($saida, $arq);
    $m['enviado_em'] = date('c');
    $m['codigo'] = $codigo;
    meta_gravar($saida, $arq, $m);
    responder(['ok' => true]);
}

/* ---------- Marcar na folha (aprovada / descartada / limpa) ---------- */
if ($acao === 'marcar') {
    $arq = basename((string) ($_POST['arquivo'] ?? ''));
    $marca = (string) ($_POST['marca'] ?? '');
    if (!preg_match('/^[\w.-]+\.png$/', $arq) || !is_file("$saida/$arq")) responder(['erro' => 'Imagem não encontrada.'], 404);
    if (!in_array($marca, ['', 'aprovada', 'descartada'], true)) responder(['erro' => 'Marca inválida.'], 400);
    $m = meta_ler($saida, $arq);
    if (!empty($m['enviado_em'])) responder(['erro' => 'Essa imagem já foi enviada ao eGestor.'], 409);
    if ($marca === '') unset($m['marca']); else $m['marca'] = $marca;
    meta_gravar($saida, $arq, $m);
    responder(['ok' => true]);
}

/* ---------- Excluir da folha (vai para a lixeira) / restaurar ---------- */
if ($acao === 'excluir' || $acao === 'restaurar') {
    $lixo = "$saida/lixeira";
    if (!is_dir($lixo)) mkdir($lixo, 0755, true);
    $nomes = array_slice((array) ($_POST['arquivos'] ?? []), 0, 500);
    $feitos = [];
    foreach ($nomes as $n) {
        $n = basename((string) $n);
        if (!preg_match('/^[\w.-]+\.png$/', $n)) continue;
        [$de, $para] = $acao === 'excluir' ? [$saida, $lixo] : [$lixo, $saida];
        if (!is_file("$de/$n")) continue;
        if ($acao === 'excluir' && !empty(meta_ler($saida, $n)['enviado_em'])) continue; // enviada não sai do histórico
        rename("$de/$n", "$para/$n");
        if (is_file("$de/$n.json")) rename("$de/$n.json", "$para/$n.json");
        $feitos[] = $n;
    }
    responder(['ok' => true, 'arquivos' => $feitos]);
}

/* ---------- Busca do EAN no Open Food Facts ---------- */
if ($acao === 'buscar') {
    $ean = so_digitos($_GET['ean'] ?? '');
    if ($ean === '') responder(['erro' => 'Informe o EAN.'], 400);
    [$code, $body] = http_get("https://world.openfoodfacts.org/api/v2/product/$ean.json?fields=product_name,brands,quantity,image_front_url,image_url");
    $d = json_decode($body, true);
    if ($code !== 200 || !is_array($d) || ($d['status'] ?? 0) !== 1) {
        responder(['encontrado' => false, 'ean_valido' => ean_valido($ean)]);
    }
    $p = $d['product'] ?? [];
    $img = $p['image_front_url'] ?? $p['image_url'] ?? null;
    if ($img) $img = preg_replace('/\.(\d+)\.(\d+)\.jpg$/', '.$1.full.jpg', $img);
    responder([
        'encontrado' => true,
        'ean_valido' => ean_valido($ean),
        'nome'   => trim(($p['product_name'] ?? '') . (preg_match('/\d/', $p['product_name'] ?? '') ? '' : ' ' . ($p['quantity'] ?? ''))),
        'marca'  => $p['brands'] ?? '',
        'imagem' => $img,
    ]);
}

/* ---------- Histórico ---------- */
if ($acao === 'historico') {
    $arqs = glob($saida . '/*.png') ?: [];
    usort($arqs, fn($a, $b) => filemtime($b) <=> filemtime($a));
    responder(['itens' => array_map(fn($f) => [
        'arquivo' => 'saida/' . basename($f),
        'nome'    => basename($f),
        'data'    => date('d/m/Y H:i', filemtime($f)),
    ] + meta_ler($saida, basename($f)), array_slice($arqs, 0, 1000))]);
}

/* ---------- Geração ---------- */
if ($acao === 'gerar') {
    $ean = so_digitos($_POST['ean'] ?? '');
    $nome = trim((string) ($_POST['nome'] ?? ''));
    $modelo = (string) ($_POST['modelo'] ?? $cfg['modelos'][0]);
    $qualidade = (string) ($_POST['qualidade'] ?? 'medium');
    $extra = trim((string) ($_POST['extra'] ?? ''));
    $refUrl = trim((string) ($_POST['ref_url'] ?? ''));
    $codigo = (int) ($_POST['codigo'] ?? 0);
    $melhorar = ($_POST['melhorar'] ?? '') === '1';       // melhorar uma foto existente
    $fonteUrl = trim((string) ($_POST['fonte_url'] ?? '')); // foto atual do produto no eGestor
    $originalLocal = basename((string) ($_POST['original'] ?? '')); // original já guardado (refazer)
    if ($cfg['openai_key'] === '') responder(['erro' => 'OPENAI_API_KEY não está no .env do projeto.'], 500);

    if (!preg_match('/^\d{8,14}$/', $ean)) responder(['erro' => 'EAN deve ter de 8 a 14 dígitos.'], 400);
    if ($nome === '') responder(['erro' => 'Informe o nome do produto.'], 400);
    if (!in_array($modelo, $cfg['modelos'], true)) responder(['erro' => 'Modelo inválido.'], 400);
    if (!in_array($qualidade, ['low', 'medium', 'high'], true)) $qualidade = 'medium';

    // Imagem de referência: upload tem prioridade; senão, foto do Open Food Facts
    $refPath = null;
    $tmp = null;
    if (!empty($_FILES['foto']['tmp_name']) && is_uploaded_file($_FILES['foto']['tmp_name'])) {
        $mime = mime_content_type($_FILES['foto']['tmp_name']);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            responder(['erro' => 'A foto precisa ser JPG, PNG ou WEBP.'], 400);
        }
        if ($_FILES['foto']['size'] > 20 * 1024 * 1024) responder(['erro' => 'Foto acima de 20 MB.'], 400);
        $refPath = $_FILES['foto']['tmp_name'];
        $refMime = $mime;
    } elseif ($originalLocal !== '' && is_file("$saida/originais/$originalLocal")) {
        $refPath = "$saida/originais/$originalLocal";
        $refMime = mime_content_type($refPath);
    } elseif ($fonteUrl !== '') {
        if (parse_url($fonteUrl, PHP_URL_SCHEME) !== 'https' || parse_url($fonteUrl, PHP_URL_HOST) !== 'v4.egestor.com.br') {
            responder(['erro' => 'Foto de origem não permitida.'], 400);
        }
        [$code, $body] = http_get($fonteUrl, 30);
        if ($code !== 200 || $body === '') responder(['erro' => 'Não consegui baixar a foto atual do eGestor.'], 502);
        $tmp = tempnam(sys_get_temp_dir(), 'ref');
        file_put_contents($tmp, $body);
        $refMime = mime_content_type($tmp);
        if (!in_array($refMime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            unlink($tmp);
            responder(['erro' => 'A foto do eGestor não é uma imagem válida.'], 502);
        }
        $refPath = $tmp;
    } elseif ($refUrl !== '') {
        $host = parse_url($refUrl, PHP_URL_HOST);
        if (parse_url($refUrl, PHP_URL_SCHEME) !== 'https' || $host !== 'images.openfoodfacts.org') {
            responder(['erro' => 'URL de referência não permitida.'], 400);
        }
        [$code, $body, $type] = http_get($refUrl, 30);
        if ($code !== 200 || $body === '') responder(['erro' => 'Não consegui baixar a foto de referência.'], 502);
        $tmp = tempnam(sys_get_temp_dir(), 'ref');
        file_put_contents($tmp, $body);
        $refMime = mime_content_type($tmp);
        if (!in_array($refMime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            unlink($tmp);
            responder(['erro' => 'A foto de referência não é uma imagem válida.'], 502);
        }
        $refPath = $tmp;
    }

    $base = 'Foto profissional de produto para catálogo de e-commerce. '
          . 'Fundo branco puro e uniforme (#FFFFFF), sem cenário, sem objetos extras, sem textos adicionais, sem marca d\'água. '
          . 'Produto inteiro, centralizado, de frente, ocupando cerca de 80% do quadro, iluminação de estúdio suave e uniforme, '
          . 'sombra de contato sutil logo abaixo do produto, nitidez alta. ';

    if ($refPath && $melhorar) {
        $prompt = $base
            . 'A imagem enviada é uma foto existente e de baixa qualidade DESTE produto (pode estar torta, escura, borrada, com reflexo ou com fundo poluído). '
            . 'Recrie a mesma foto com qualidade de estúdio: mantenha o produto, o formato, a embalagem, o rótulo, os textos, as cores e o logotipo '
            . 'exatamente como no original, sem inventar, traduzir, remover ou alterar nenhum elemento. Corrija enquadramento, perspectiva, luz, '
            . 'nitidez e cor, e troque o fundo por branco puro. Produto: ' . $nome . '.';
        $modo = 'melhoria';
    } elseif ($refPath) {
        $prompt = $base
            . 'Use a imagem enviada como referência EXATA do produto: mantenha formato, embalagem, rótulo, textos, cores e logotipo '
            . 'idênticos ao original, sem inventar, traduzir ou alterar nenhum elemento. Apenas isole o produto, corrija perspectiva e '
            . 'iluminação e coloque-o sobre o fundo branco. Produto: ' . $nome . '.';
        $modo = 'referencia';
    } else {
        $prompt = $base . 'Produto: ' . $nome . '. Embalagem realista e coerente com esse tipo de produto.';
        $modo = 'ilustrativa';
    }
    if ($extra !== '') $prompt .= ' Observações: ' . mb_substr($extra, 0, 500) . '.';

    if ($refPath) {
        $r = openai('edits', [
            'model' => $modelo,
            'image[]' => new CURLFile($refPath, $refMime, 'referencia'),
            'prompt' => $prompt,
            'size' => '1024x1024',
            'quality' => $qualidade,
            'output_format' => 'png',
        ], true, $cfg['openai_key']);
    } else {
        $r = openai('generations', [
            'model' => $modelo,
            'prompt' => $prompt,
            'size' => '1024x1024',
            'quality' => $qualidade,
            'output_format' => 'png',
            'n' => 1,
        ], false, $cfg['openai_key']);
    }
    if (isset($r['erro'])) { if ($tmp) @unlink($tmp); responder(['erro' => $r['erro']], 502); }

    if (!is_dir($saida)) mkdir($saida, 0755, true);
    $sufixo = ['ilustrativa' => '-ilustrativa', 'melhoria' => '-melhoria'][$modo] ?? '';
    $arquivo = $ean . ($codigo > 0 ? "-p$codigo" : '') . '-' . date('Ymd-His') . $sufixo . '.png';
    file_put_contents("$saida/$arquivo", $r['png']);

    // No modo melhoria guarda a foto original para o "antes e depois" e para refazer
    $original = null;
    if ($modo === 'melhoria') {
        if ($originalLocal !== '' && $refPath === "$saida/originais/$originalLocal") {
            $original = $originalLocal;
        } else {
            if (!is_dir("$saida/originais")) mkdir("$saida/originais", 0755, true);
            $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$refMime] ?? 'img';
            $original = pathinfo($arquivo, PATHINFO_FILENAME) . '-original.' . $ext;
            copy($refPath, "$saida/originais/$original");
        }
    }
    if ($tmp) @unlink($tmp);

    meta_gravar($saida, $arquivo, array_filter([
        'codigo' => $codigo ?: null, 'ean' => $ean, 'produto' => $nome, 'modo' => $modo,
        'modelo' => $modelo, 'qualidade' => $qualidade, 'gerado_em' => date('c'),
        'original' => $original ? "saida/originais/$original" : null,
        'ref_url' => $refUrl !== '' && $modo === 'referencia' ? $refUrl : null,
        'extra' => $extra !== '' ? $extra : null,
    ], fn($v) => $v !== null));

    responder([
        'ok' => true,
        'modo' => $modo,
        'arquivo' => 'saida/' . $arquivo,
        'nome_arquivo' => $arquivo,
        'codigo' => $codigo ?: null,
        'original' => $original ? "saida/originais/$original" : null,
        'usage' => $r['usage'],
    ]);
}

responder(['erro' => 'Ação inválida.'], 400);
