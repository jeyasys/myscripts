<?php
declare(strict_types=1);

/*
 * Standalone upload page. Serve over HTTPS with PHP 7.4 or later.
 * Set these environment variables in the PHP worker:
 *   UPLOAD_PASSWORD_HASH  Output of PHP password_hash($password, PASSWORD_DEFAULT).
 *   UPLOAD_DIR            Absolute path to a private, writable directory outside
 *                         every web root and web server alias, including this script's folder.
 * Sign in with username "upload" and the password used to create the hash.
 * Set file_uploads=On, upload_max_filesize=20M, and post_max_size=21M or more.
 * The web server's request limit must also leave room for multipart form data.
 */

const MAX_UPLOAD_BYTES = 20 * 1024 * 1024;

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');

function fail(int $code, string $message): void
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    exit($message);
}

function upload_response(int $code, string $message): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['message' => $message], JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function path_prefix(string $path): string
{
    $path = rtrim($path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
}

$https = strtolower($_SERVER['HTTPS'] ?? '');
$localDevelopment = PHP_SAPI === 'cli-server'
    && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
if (!in_array($https, ['on', '1'], true) && !$localDevelopment) {
    fail(403, 'HTTPS is required.');
}

$passwordHash = getenv('$2y$12$hnz1j6JVFV8/95Vta8avIu5gwTcUqY7r5t.0RYEWEFO/lqWnKyLqK');
if ($passwordHash === false || $passwordHash === '') {
    fail(503, 'Upload service is not configured.');
}
if (($_SERVER['PHP_AUTH_USER'] ?? '') !== 'upload'
    || !password_verify($_SERVER['PHP_AUTH_PW'] ?? '', $passwordHash)) {
    header('WWW-Authenticate: Basic realm="File upload"');
    fail(401, 'Sign in to upload files.');
}

$configuredDir = getenv('UPLOAD_DIR') ?: '';
$storage = $configuredDir === '' ? false : realpath($configuredDir);
$documentRoot = empty($_SERVER['DOCUMENT_ROOT']) ? false : realpath($_SERVER['DOCUMENT_ROOT']);
$scriptDir = realpath(__DIR__);
if ($storage === false || $documentRoot === false || $scriptDir === false
    || !is_dir($storage) || !is_writable($storage)
    || strpos(path_prefix($storage), path_prefix($documentRoot)) === 0
    || strpos(path_prefix($documentRoot), path_prefix($storage)) === 0
    || strpos(path_prefix($storage), path_prefix($scriptDir)) === 0
    || strpos(path_prefix($scriptDir), path_prefix($storage)) === 0) {
    fail(503, 'Configure a writable upload directory outside the web root.');
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method === 'POST') {
    if (($_SERVER['HTTP_X_UPLOAD_REQUEST'] ?? '') !== '1') {
        upload_response(403, 'Upload request rejected.');
    }

    $file = $_FILES['file'] ?? [];
    $error = $file['error'] ?? null;
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        upload_response(413, 'The file exceeds the server upload limit (20 MB maximum).');
    }
    if ($error === null || $error === UPLOAD_ERR_NO_FILE) {
        upload_response(400, 'No file received. Check the server’s upload settings.');
    }
    if ($error === UPLOAD_ERR_PARTIAL) {
        upload_response(400, 'Upload was interrupted. Try again.');
    }
    if ($error !== UPLOAD_ERR_OK) {
        upload_response(400, 'The server could not receive the file.');
    }

    $tmpFile = $file['tmp_name'];
    $size = is_uploaded_file($tmpFile) ? @filesize($tmpFile) : false;
    if ($size === false) {
        upload_response(400, 'Could not verify the uploaded file.');
    }
    if ($size > MAX_UPLOAD_BYTES) {
        upload_response(413, 'The file exceeds 20 MB.');
    }

    $name = $file['name'];
    if ($name === '' || strlen($name) > 240 || $name[0] === '.'
        || rtrim($name, '. ') !== $name || strpbrk($name, "<>:\"/\\|?*") !== false
        || preg_match('/[\x00-\x1F\x7F]/', $name) === 1
        || preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9¹²³]|LPT[1-9¹²³])(?: *\.|$)/iu', $name) !== 0) {
        upload_response(400, 'Use a valid filename.');
    }

    $uploadId = bin2hex(random_bytes(12));
    $uploadDir = $storage . DIRECTORY_SEPARATOR . $uploadId;
    if (!@mkdir($uploadDir, 0700)) {
        upload_response(500, 'Could not create the upload folder.');
    }
    $destination = $uploadDir . DIRECTORY_SEPARATOR . $name;
    if (!@copy($tmpFile, $destination)) {
        if (is_file($destination)) {
            @unlink($destination);
        }
        @rmdir($uploadDir);
        upload_response(500, 'Could not save the uploaded file.');
    }
    upload_response(201, 'Saved to ' . $uploadId . '/' . $name);
}

if ($method !== 'GET') {
    header('Allow: GET, POST');
    fail(405, 'Method not allowed.');
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Upload files</title>
  <style>
    body{font:16px system-ui,sans-serif;margin:2rem auto;max-width:42rem;padding:0 1rem}
    label{display:block;font-weight:600;margin-bottom:.5rem}
    input,button{font:inherit}
    input{max-width:100%;margin:0 0 1rem}
    button{display:block;padding:.45rem .8rem;cursor:pointer}
    li{margin:.5rem 0;overflow-wrap:anywhere}
  </style>
</head>
<body>
  <h1>Upload files</h1>
  <form id="upload-form">
    <label for="files">Choose files (20 MB maximum per file)</label>
    <input id="files" type="file" multiple required>
    <button type="submit">Upload</button>
  </form>
  <noscript>Enable JavaScript to upload files.</noscript>
  <ul id="results" aria-live="polite"></ul>
  <script>
    const form = document.getElementById('upload-form');
    const picker = document.getElementById('files');
    const button = form.querySelector('button');
    const results = document.getElementById('results');
    const maxBytes = <?= MAX_UPLOAD_BYTES ?>;

    async function upload(file) {
      const data = new FormData();
      data.append('file', file);
      const response = await fetch(location.href, {
        method: 'POST', headers: {'X-Upload-Request': '1'}, body: data
      });
      if ((response.headers.get('Content-Type') || '').includes('application/json')) {
        const result = await response.json();
        return result.message;
      }
      return response.status === 413
        ? 'The request exceeded the web server’s upload limit.'
        : `Upload failed (HTTP ${response.status}).`;
    }

    form.addEventListener('submit', async event => {
      event.preventDefault();
      const files = Array.from(picker.files);
      results.replaceChildren();
      picker.disabled = button.disabled = true;
      try {
        for (const file of files) {
          const item = document.createElement('li');
          item.textContent = `${file.name}: Uploading…`;
          results.appendChild(item);
          try {
            const message = file.size > maxBytes ? 'The file exceeds 20 MB.' : await upload(file);
            item.textContent = `${file.name}: ${message}`;
          } catch {
            item.textContent = `${file.name}: Upload failed. Check the connection and try again.`;
          }
        }
      } finally {
        picker.disabled = button.disabled = false;
      }
    });
  </script>
</body>
</html>
