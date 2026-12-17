<?php
declare(strict_types=1);

/*
 * Serve over HTTPS with PHP 7.4 or later. Sign in as "upload" with the password
 * used to create the configured hash. PHP must be able to write to this folder.
 * Uploads are stored here as guarded PHP files. Use the uploader's download
 * links to retrieve the original files. This host must process .php files as PHP.
 * Set file_uploads=On, upload_max_filesize=20M, and post_max_size=21M or more.
 * The web server's request limit must also leave room for multipart form data.
 */

const MAX_UPLOAD_BYTES = 20 * 1024 * 1024;
const STORED_FILE_HEADER = "<?php http_response_code(404); exit; __halt_compiler();\n";

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');

function fail(int $code, string $message): void
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    exit($message);
}

function upload_response(int $code, string $message, ?string $id = null): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['message' => $message, 'id' => $id], JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function stored_file(string $id): string
{
    return __DIR__ . DIRECTORY_SEPARATOR . 'upload-' . $id . '.php';
}

function encoded_length(int $size): int
{
    return 4 * intdiv($size + 2, 3);
}

function download_upload(string $id): void
{
    if (preg_match('/\A[a-f0-9]{32}\z/', $id) !== 1) {
        fail(404, 'File not found.');
    }
    $file = stored_file($id);
    $source = is_link($file) ? false : @fopen($file, 'rb');
    if ($source === false || fgets($source, 128) !== STORED_FILE_HEADER) {
        fail(404, 'File not found.');
    }
    $metadata = json_decode(fgets($source, 2048) ?: '', true);
    $name = $metadata['name'] ?? null;
    $size = $metadata['size'] ?? null;
    if (!is_string($name) || !is_int($size) || $size < 0 || $size > MAX_UPLOAD_BYTES
        || (fstat($source)['size'] ?? -1) !== ftell($source) + encoded_length($size)
        || stream_filter_append($source, 'convert.base64-decode', STREAM_FILTER_READ) === false) {
        fail(404, 'Stored file is incomplete.');
    }
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . $size);
    header("Content-Disposition: attachment; filename=\"download\"; filename*=UTF-8''" . rawurlencode($name));
    fpassthru($source);
    fclose($source);
    exit;
}

$https = strtolower($_SERVER['HTTPS'] ?? '');
$localDevelopment = PHP_SAPI === 'cli-server'
    && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
if (!in_array($https, ['on', '1'], true) && !$localDevelopment) {
    fail(403, 'HTTPS is required.');
}

$passwordHash = '$2y$12$hnz1j6JVFV8/95Vta8avIu5gwTcUqY7r5t.0RYEWEFO/lqWnKyLqK';
if (($_SERVER['PHP_AUTH_USER'] ?? '') !== 'upload'
    || !password_verify($_SERVER['PHP_AUTH_PW'] ?? '', $passwordHash)) {
    header('WWW-Authenticate: Basic realm="File upload"');
    fail(401, 'Sign in to upload files.');
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method === 'GET' && isset($_GET['download'])) {
    download_upload(is_string($_GET['download']) ? $_GET['download'] : '');
}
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

    $source = @fopen($tmpFile, 'rb');
    if ($source === false || stream_filter_append($source, 'convert.base64-encode', STREAM_FILTER_READ) === false) {
        upload_response(500, 'Could not read the uploaded file.');
    }
    $uploadId = bin2hex(random_bytes(16));
    $destination = stored_file($uploadId);
    $output = @fopen($destination, 'xb');
    if ($output === false) {
        upload_response(500, 'PHP could not write to the folder containing upload.php.');
    }
    $header = STORED_FILE_HEADER . json_encode(['name' => $name, 'size' => $size]) . "\n";
    $saved = @fwrite($output, $header) === strlen($header)
        && @stream_copy_to_stream($source, $output) === encoded_length($size);
    $closed = fclose($output);
    fclose($source);
    if (!$saved || !$closed) {
        @unlink($destination);
        upload_response(500, 'Could not save the entire file.');
    }
    upload_response(201, 'Uploaded.', $uploadId);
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
        return response.json();
      }
      return {message: response.status === 413
        ? 'The request exceeded the web server’s upload limit.'
        : `Upload failed (HTTP ${response.status}).`};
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
            const result = file.size > maxBytes ? {message: 'The file exceeds 20 MB.'} : await upload(file);
            item.textContent = `${file.name}: ${result.message}`;
            if (/^[a-f0-9]{32}$/.test(result.id)) {
              const download = document.createElement('a');
              download.href = `?download=${result.id}`;
              download.textContent = 'Download';
              item.append(' ', download);
            }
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
