<?php
declare(strict_types=1);

/*
 * Serve over HTTPS with PHP 7.4 or later. Sign in as "upload" with the
 * password used to create the configured hash. Place this page beside your
 * existing Duplicator backup. It compares the uploaded installer to the
 * matching installer embedded in that backup before saving the original file.
 * Set upload_max_filesize=20M and post_max_size=21M or more.
 * This uploader expires 30 minutes after its server-side modification time.
 */

const MAX_UPLOAD_BYTES = 20 * 1024 * 1024;
const UPLOADER_LIFETIME_SECONDS = 30 * 60;
const LEGACY_UPLOAD_HEADER = "<?php http_response_code(404); exit; __halt_compiler();\n";

/** Compare a browser upload against one named, root-level Duplicator member. */
function daf_matches_installer(string $archivePath, string $memberName, string $installerBytes): bool
{
    if ($memberName === '' || strpbrk($memberName, "/\\\0") !== false) {
        throw new RuntimeException('Expected a root-level installer name.');
    }
    if ($installerBytes === '' || strlen($installerBytes) > 20 * 1024 * 1024) {
        return false;
    }

    clearstatcache(true, $archivePath);
    $entry = @lstat($archivePath);
    if ($entry === false || ($entry['mode'] & 0170000) !== 0100000) {
        throw new RuntimeException('The matching archive must be a regular file.');
    }
    $archive = @fopen($archivePath, 'rb');
    if ($archive === false) {
        throw new RuntimeException('The matching archive could not be opened.');
    }
    try {
        $opened = fstat($archive);
        if ($opened === false || ($opened['mode'] & 0170000) !== 0100000
            || $opened['dev'] !== $entry['dev'] || $opened['ino'] !== $entry['ino']) {
            throw new RuntimeException('The matching archive changed while opening it.');
        }
        return (new DafInstallerComparison($archive, $opened['size']))->matches($memberName, $installerBytes);
    } finally {
        fclose($archive);
    }
}

final class DafInstallerComparison
{
    private const ARCHIVE_INDEX = '__dup__archive__index.json';
    private const COMPRESSED = 1;
    private const ENCRYPTED = 2;
    private const MAX_BLOCK_BYTES = 21 * 1024 * 1024;
    private const MAX_ENCODED_FILE_BYTES = 42 * 1024 * 1024;

    /** @var resource */
    private $archive;
    private int $archiveSize;
    private bool $legacy;
    private int $archiveFlags;
    private int $recordsLeft = 500000;
    private float $deadline;

    /** @param resource $archive */
    public function __construct($archive, int $archiveSize)
    {
        $this->archive = $archive;
        $this->archiveSize = $archiveSize;
        $this->deadline = microtime(true) + 8;

        $this->expect('<A>');
        $version = $this->field('V', 24);
        if (preg_match('/\A[1-5](?:\.[0-9]+){2}\z/', $version) !== 1) {
            throw new RuntimeException('Unsupported Duplicator archive version.');
        }
        $this->legacy = version_compare($version, '5.0.0', '<');
        if ($this->legacy) {
            $compressed = filter_var($this->field('C', 8), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($compressed === null) {
                throw new RuntimeException('Invalid archive compression setting.');
            }
            $this->archiveFlags = $compressed ? self::COMPRESSED : 0;
        } else {
            $this->archiveFlags = $this->flags();
            if ($this->field('P', 256) !== '') {
                throw new RuntimeException('Encrypted Duplicator archives are unsupported.');
            }
        }
        $this->expect('</A>');
    }

    public function matches(string $memberName, string $installerBytes): bool
    {
        $start = $this->position();
        $first = $this->record();
        if ($first !== null && $first['type'] === 'F' && $first['name'] === self::ARCHIVE_INDEX) {
            $indexOffset = $this->extraOffset($first);
            if ($indexOffset !== 0) {
                $this->seek($indexOffset);
            }
        } else {
            $this->seek($start);
        }

        while (($record = $this->record()) !== null) {
            if ($record['type'] !== 'F') {
                continue;
            }
            if ($record['name'] !== $memberName) {
                $this->consumeFile($record);
                continue;
            }
            if ($record['size'] !== strlen($installerBytes)) {
                return false;
            }
            $matches = true;
            $this->consumeFile($record, static function (string $block, int $offset) use ($installerBytes, &$matches): void {
                if ($block !== substr($installerBytes, $offset, strlen($block))) {
                    $matches = false;
                }
            });
            return $matches;
        }
        return false;
    }

    private function extraOffset(array $record): int
    {
        if ($record['size'] === 0 || $record['size'] > 4096) {
            throw new RuntimeException('Invalid Duplicator archive index size.');
        }
        $content = '';
        $this->consumeFile($record, static function (string $block) use (&$content): void {
            $content .= $block;
        });
        $index = json_decode(rtrim($content, "\0"), true, 8);
        if (!is_array($index)) {
            throw new RuntimeException('Invalid Duplicator archive index.');
        }
        $offset = $index['extraPos'] ?? 0;
        if ($offset === 0) {
            return 0;
        }
        if (!is_int($offset) || $offset < $this->position() || $offset >= $this->archiveSize) {
            throw new RuntimeException('The archive index points outside the file records.');
        }
        return $offset;
    }

    private function record(): ?array
    {
        if ($this->position() === $this->archiveSize) {
            return null;
        }
        $this->checkBudget();
        $marker = $this->read(3);
        if ($marker !== '<D>' && $marker !== '<F>') {
            throw new RuntimeException('Invalid Duplicator member header.');
        }
        $type = $marker[1];
        $size = $type === 'F' ? $this->number('FS') : 0;
        $this->field('MT', 24);
        $this->field('P', 24);
        $flags = $type === 'F' && !$this->legacy ? $this->flags() : $this->archiveFlags;
        if ($type === 'F') {
            $this->field('HA', 32);
        }
        $length = $this->number('RPL');
        if ($length < 1 || $length > 4096) {
            throw new RuntimeException('Invalid Duplicator member path length.');
        }
        $this->expect('<RP>');
        $name = $this->read($length);
        $this->expect('</RP></' . $type . '>');
        return ['type' => $type, 'size' => $size, 'flags' => $flags, 'name' => $name];
    }

    private function consumeFile(array $record, ?callable $onBlock = null): void
    {
        $offset = 0;
        $storedTotal = 0;
        while ($offset < $record['size']) {
            $this->checkBudget();
            $this->expect('<G>');
            $size = $this->number('OS');
            $storedSize = $this->number('SS');
            $hash = $this->field('HA', 32);
            $this->expect('</G>');
            if ($size < 1 || $size > $record['size'] - $offset || $storedSize < 1
                || $storedSize > $this->archiveSize - $this->position()) {
                throw new RuntimeException('Invalid Duplicator data block size.');
            }
            if ($onBlock === null) {
                $this->seek($this->position() + $storedSize);
            } else {
                $storedTotal += $storedSize;
                if ($storedSize > self::MAX_BLOCK_BYTES || $storedTotal > self::MAX_ENCODED_FILE_BYTES) {
                    throw new RuntimeException('The stored member exceeds the archive verification limit.');
                }
                $stored = $this->read($storedSize);
                $block = ($record['flags'] & self::COMPRESSED) !== 0 ? @gzinflate($stored, $size) : $stored;
                if ($block === false || strlen($block) !== $size
                    || hash('crc32b', $this->legacy ? $stored : $block) !== strtolower($hash)) {
                    throw new RuntimeException('Duplicator data block failed its integrity check.');
                }
                $onBlock($block, $offset);
            }
            $offset += $size;
        }
    }

    private function flags(): int
    {
        $this->expect('<X>');
        $flags = unpack('v', $this->read(2))[1];
        $this->expect('</X>');
        if (($flags & self::ENCRYPTED) !== 0) {
            throw new RuntimeException('Encrypted Duplicator archives are unsupported.');
        }
        if (($flags & ~self::COMPRESSED) !== 0) {
            throw new RuntimeException('Unsupported Duplicator archive flags.');
        }
        return $flags;
    }

    private function number(string $name): int
    {
        $value = $this->field($name, 20);
        if (preg_match('/\A[0-9]+\z/', $value) !== 1) {
            throw new RuntimeException('Invalid numeric Duplicator field.');
        }
        $value = ltrim($value, '0');
        $limit = (string) PHP_INT_MAX;
        if (strlen($value) > strlen($limit) || (strlen($value) === strlen($limit) && strcmp($value, $limit) > 0)) {
            throw new RuntimeException('Duplicator size exceeds this server’s integer range.');
        }
        return (int) $value;
    }

    private function field(string $name, int $maxLength): string
    {
        $this->expect('<' . $name . '>');
        $start = $this->position();
        $end = '</' . $name . '>';
        $value = stream_get_line($this->archive, $maxLength + strlen($end) + 1, $end);
        if ($value === false || strlen($value) > $maxLength
            || $this->position() - $start !== strlen($value) + strlen($end)) {
            throw new RuntimeException('Invalid Duplicator archive field.');
        }
        return $value;
    }

    private function position(): int
    {
        $position = ftell($this->archive);
        if ($position === false) {
            throw new RuntimeException('Could not read the archive position.');
        }
        return $position;
    }

    private function expect(string $bytes): void
    {
        if ($this->read(strlen($bytes)) !== $bytes) {
            throw new RuntimeException('Unexpected Duplicator archive marker.');
        }
    }

    private function read(int $length): string
    {
        if ($length > $this->archiveSize - $this->position()) {
            throw new RuntimeException('Truncated Duplicator archive.');
        }
        $bytes = fread($this->archive, $length);
        if ($bytes === false || strlen($bytes) !== $length) {
            throw new RuntimeException('Truncated Duplicator archive.');
        }
        return $bytes;
    }

    private function seek(int $offset): void
    {
        if ($offset < 0 || $offset > $this->archiveSize || fseek($this->archive, $offset) !== 0) {
            throw new RuntimeException('Invalid Duplicator archive position.');
        }
    }

    private function checkBudget(): void
    {
        $this->recordsLeft--;
        if ($this->recordsLeft < 0 || microtime(true) > $this->deadline) {
            throw new RuntimeException('The archive exceeded the verification scan limit.');
        }
    }
}

function stop(int $code, string $message): void
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    exit($message);
}

function respond(int $code, string $message, ?string $file = null): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['message' => $message, 'file' => $file], JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function uploader_remaining_ms(array $state): int
{
    $secondsLeft = $state['mtime'] + UPLOADER_LIFETIME_SECONDS - microtime(true);
    return (int) ceil(max(0, $secondsLeft) * 1000);
}

function uploader_version(array $state): string
{
    return implode(':', [$state['dev'], $state['ino'], $state['mtime'], $state['ctime'], $state['size']]);
}

function remove_uploader(array $expected): bool
{
    clearstatcache(true, __FILE__);
    $current = @stat(__FILE__);
    if ($current === false) {
        return !is_file(__FILE__);
    }
    if (uploader_version($current) !== uploader_version($expected)) {
        return false;
    }
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate(__FILE__, true);
    }
    if (@unlink(__FILE__)) {
        return true;
    }
    clearstatcache(true, __FILE__);
    return !is_file(__FILE__);
}

function active_uploader(?string $stage = null): array
{
    clearstatcache(true, __FILE__);
    $state = @stat(__FILE__);
    if ($state !== false && uploader_remaining_ms($state) > 0) {
        return $state;
    }
    if ($stage !== null) {
        @unlink($stage);
    }
    if ($state === false) {
        stop(410, 'The uploader is no longer available.');
    }
    $removed = remove_uploader($state);
    stop(410, $removed ? 'The uploader expired and was deleted.' : 'The uploader expired. PHP could not remove the file.');
}

function zip_matches_installer(string $archive, string $member, string $installer): bool
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('Enable PHP’s ZIP extension to check this backup.');
    }
    $zip = new ZipArchive();
    if ($zip->open($archive, ZipArchive::CHECKCONS) !== true) {
        throw new RuntimeException('PHP could not open the ZIP backup.');
    }
    try {
        $entry = $zip->statName($member);
        $size = strlen($installer);
        if ($entry === false || $entry['size'] !== $size) {
            return false;
        }
        $reader = $zip->getStream($member);
        if ($reader === false) {
            throw new RuntimeException('PHP could not read the installer in this ZIP backup.');
        }
        try {
            for ($offset = 0; $offset < $size; $offset += strlen($chunk)) {
                $chunk = @fread($reader, min(65536, $size - $offset));
                if ($chunk === false || $chunk === '' || $chunk !== substr($installer, $offset, strlen($chunk))) {
                    return false;
                }
            }
            return @fread($reader, 1) === '';
        } finally {
            fclose($reader);
        }
    } finally {
        $zip->close();
    }
}

function matches_legacy_wrapper(string $path, string $name, string $installer): bool
{
    $reader = @fopen($path, 'rb');
    if ($reader === false) {
        return false;
    }
    try {
        if (fgets($reader, 128) !== LEGACY_UPLOAD_HEADER) {
            return false;
        }
        $meta = json_decode(fgets($reader, 2048) ?: '', true);
        if (($meta['name'] ?? null) !== $name || ($meta['size'] ?? null) !== strlen($installer)) {
            return false;
        }
        if (stream_filter_append($reader, 'convert.base64-decode', STREAM_FILTER_READ) === false) {
            return false;
        }
        return stream_get_contents($reader, strlen($installer) + 1) === $installer;
    } finally {
        fclose($reader);
    }
}

function installer_saved(int $code, string $message, string $name): void
{
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    $lastSlash = strrpos($script, '/');
    if ($lastSlash !== false && $script[0] === '/') {
        $directory = trim(substr($script, 0, $lastSlash), '/');
        $segments = array_map(static function (string $segment): string {
            return rawurlencode(rawurldecode($segment));
        }, explode('/', $directory));
        $prefix = $directory === '' ? '/' : '/' . implode('/', $segments) . '/';
        header('X-LiteSpeed-Purge: url=' . $prefix . rawurlencode($name));
    }
    respond($code, $message, $name);
}

function publish_installer(string $name, string $installer): void
{
    active_uploader();
    $target = __DIR__ . DIRECTORY_SEPARATOR . $name;
    if (is_link($target)) {
        respond(409, 'A different file already uses this name.');
    }
    $replaceWrapper = false;
    if (file_exists($target)) {
        if (is_file($target) && @file_get_contents($target, false, null, 0, strlen($installer) + 1) === $installer) {
            installer_saved(200, 'Already saved.', $name);
        }
        $replaceWrapper = is_file($target) && matches_legacy_wrapper($target, $name, $installer);
        if (!$replaceWrapper) {
            respond(409, 'A different file already uses this name.');
        }
    }

    $stage = __DIR__ . DIRECTORY_SEPARATOR . '.duplicator-' . bin2hex(random_bytes(16)) . '.tmp';
    $writer = @fopen($stage, 'xb');
    if ($writer === false) {
        respond(500, 'PHP could not write to the folder containing this uploader.');
    }
    @chmod($stage, 0600);
    $written = @fwrite($writer, $installer);
    $closed = fclose($writer);
    $saved = false;
    if ($written === strlen($installer) && $closed) {
        active_uploader($stage);
        // The stage contains only bytes already verified against the backup.
        @chmod($stage, 0644);
        if ($replaceWrapper) {
            $saved = @rename($stage, $target);
        } elseif (function_exists('link')) {
            $saved = @link($stage, $target);
        }
        if (!$saved && !$replaceWrapper) {
            $reserve = @fopen($target, 'xb');
            if ($reserve !== false) {
                fclose($reserve);
                $saved = @rename($stage, $target);
                if (!$saved) {
                    @unlink($target);
                }
            }
        }
    }
    if (file_exists($stage)) {
        @unlink($stage);
    }
    if (!$saved) {
        respond(500, 'PHP could not publish the installer in this folder.');
    }
    installer_saved(201, 'Saved.', $name);
}

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');

$https = strtolower($_SERVER['HTTPS'] ?? '');
$localDevelopment = PHP_SAPI === 'cli-server'
    && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
if (!in_array($https, ['on', '1'], true) && !$localDevelopment) {
    stop(403, 'HTTPS is required.');
}

$uploader = active_uploader();
$passwordHash = '$2y$12$hnz1j6JVFV8/95Vta8avIu5gwTcUqY7r5t.0RYEWEFO/lqWnKyLqK';
if (($_SERVER['PHP_AUTH_USER'] ?? '') !== 'upload'
    || !password_verify($_SERVER['PHP_AUTH_PW'] ?? '', $passwordHash)) {
    header('WWW-Authenticate: Basic realm="File upload"');
    stop(401, 'Sign in to upload files.');
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$action = $_GET['action'] ?? '';
$deleteToken = hash_hmac('sha256', __FILE__ . ':' . uploader_version($uploader), $passwordHash);
if ($action === 'delete') {
    if ($method !== 'POST') {
        header('Allow: POST');
        stop(405, 'Use the delete button to remove the uploader.');
    }
    if (!hash_equals($deleteToken, $_SERVER['HTTP_X_UPLOAD_DELETE'] ?? '')) {
        stop(403, 'Delete request rejected. Reload the uploader and try again.');
    }
    if (!remove_uploader($uploader)) {
        stop(500, 'PHP could not remove this uploader.');
    }
    stop(200, 'Uploader deleted.');
}
if ($method === 'GET' && $action === 'expiry') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['remainingMs' => uploader_remaining_ms(active_uploader())]);
    exit;
}
if ($method === 'POST') {
    if (($_SERVER['HTTP_X_UPLOAD_REQUEST'] ?? '') !== '1') {
        respond(403, 'Upload request rejected.');
    }
    $file = $_FILES['file'] ?? [];
    $error = $file['error'] ?? null;
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        respond(413, 'The file exceeds the server upload limit (20 MB maximum).');
    }
    if ($error !== UPLOAD_ERR_OK) {
        respond(400, 'No complete file received. Try again or check PHP’s upload settings.');
    }

    $tmp = $file['tmp_name'];
    $size = is_uploaded_file($tmp) ? @filesize($tmp) : false;
    if ($size === false || $size === 0) {
        respond(400, 'Could not read the uploaded installer.');
    }
    if ($size > MAX_UPLOAD_BYTES) {
        respond(413, 'The file exceeds 20 MB.');
    }

    $name = $file['name'];
    if (preg_match('/\A(?:([a-zA-Z0-9][a-zA-Z0-9._-]{0,219})_)?installer\.php\z/', $name, $names) !== 1) {
        respond(400, 'Choose the original Duplicator installer PHP file.');
    }
    $stem = $names[1] ?? '';
    $backupNames = $stem === '' ? (@scandir(__DIR__) ?: []) : [$stem . '_archive.daf', $stem . '_archive.zip'];
    $archives = [];
    foreach ($backupNames as $backupName) {
        $path = __DIR__ . DIRECTORY_SEPARATOR . $backupName;
        if (preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,219}_archive\.(daf|zip)\z/', $backupName)
            && !is_link($path) && is_file($path)) {
            $archives[] = $path;
        }
    }
    if (!$archives) {
        respond(422, 'The matching Duplicator backup must already be in this folder.');
    }
    if ($stem === '' && count($archives) !== 1) {
        respond(409, 'This folder has several backups. Choose the full installer filename from Duplicator.');
    }

    $installer = @file_get_contents($tmp, false, null, 0, MAX_UPLOAD_BYTES + 1);
    if ($installer === false || strlen($installer) !== $size) {
        respond(400, 'Could not read the complete uploaded installer.');
    }
    $readerError = null;
    foreach ($archives as $archive) {
        if (!preg_match('/\A(.+)_archive\.(daf|zip)\z/', basename($archive), $backup)) {
            continue;
        }
        $memberNames = [$backup[1] . '_installer-backup.php', 'installer-backup.php'];
        try {
            foreach ($memberNames as $member) {
                $matches = $backup[2] === 'daf'
                    ? daf_matches_installer($archive, $member, $installer)
                    : zip_matches_installer($archive, $member, $installer);
                if ($matches) {
                    publish_installer($name, $installer);
                }
            }
        } catch (RuntimeException $error) {
            $readerError = $error->getMessage();
        }
    }
    respond(422, $readerError ?? 'The uploaded file does not match the installer stored in this backup.');
}

if ($method !== 'GET') {
    header('Allow: GET, POST');
    stop(405, 'Method not allowed.');
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Upload Duplicator installers</title>
  <style>
    body{font:16px system-ui,sans-serif;margin:2rem auto;max-width:42rem;padding:0 1rem}
    label{display:block;font-weight:600;margin-bottom:.5rem}
    input,button{font:inherit}
    input{max-width:100%;margin:0 0 1rem}
    button{display:block;padding:.45rem .8rem;cursor:pointer}
    .controls:not([hidden]){display:flex;align-items:center;flex-wrap:wrap;gap:.75rem}
    li{margin:.5rem 0;overflow-wrap:anywhere}
  </style>
</head>
<body>
  <h1>Upload Duplicator installers</h1>
  <div class="controls" id="uploader-controls">
    <button id="delete-uploader" type="button">Delete this uploader</button>
    <span>Expires in <span id="time-left">30:00</span></span>
  </div>
  <p id="uploader-status" role="status" hidden></p>
  <p>Place each matching backup in this folder before submitting its installer.</p>
  <form id="upload-form">
    <label for="files">Choose installers (20 MB maximum per file)</label>
    <input id="files" type="file" accept=".php" multiple required>
    <button type="submit">Upload</button>
  </form>
  <noscript>Enable JavaScript to upload installers.</noscript>
  <ul id="results" aria-live="polite"></ul>
  <script>
    const form = document.getElementById('upload-form');
    const picker = document.getElementById('files');
    const button = form.querySelector('button');
    const results = document.getElementById('results');
    const controls = document.getElementById('uploader-controls');
    const deleteButton = document.getElementById('delete-uploader');
    const timeLeft = document.getElementById('time-left');
    const status = document.getElementById('uploader-status');
    const maxBytes = <?= MAX_UPLOAD_BYTES ?>;
    const deleteToken = <?= json_encode($deleteToken) ?>;
    let deadline = Date.now() + <?= uploader_remaining_ms($uploader) ?>;
    let nextExpiryCheck = 0;
    let stopped = false;

    function uploaderAction(action) {
      const url = new URL(location.href);
      url.searchParams.set('action', action);
      return url;
    }

    function showStatus(message) {
      status.textContent = message;
      status.hidden = false;
    }

    function stopUploader(message) {
      stopped = true;
      clearInterval(countdown);
      controls.hidden = form.hidden = true;
      showStatus(message);
    }

    async function checkExpiry() {
      try {
        const response = await fetch(uploaderAction('expiry'), {cache: 'no-store'});
        if (response.status === 410 || response.status === 404) {
          stopUploader(response.status === 410 ? await response.text() : 'The uploader is no longer available.');
        } else if (response.ok) {
          const result = await response.json();
          deadline = Date.now() + result.remainingMs;
          nextExpiryCheck = Date.now() + 1000;
        } else {
          throw new Error('Could not confirm expiry');
        }
      } catch {
        showStatus('Waiting to confirm the uploader expired.');
        nextExpiryCheck = Date.now() + 5000;
      }
    }

    function updateCountdown() {
      const now = Date.now();
      const seconds = Math.ceil(Math.max(0, deadline - now) / 1000);
      timeLeft.textContent = `${String(Math.floor(seconds / 60)).padStart(2, '0')}:${String(seconds % 60).padStart(2, '0')}`;
      if (seconds === 0 && now >= nextExpiryCheck) {
        nextExpiryCheck = Infinity;
        void checkExpiry();
      }
    }

    const countdown = setInterval(updateCountdown, 1000);
    updateCountdown();
    document.addEventListener('visibilitychange', () => {
      if (!document.hidden && !stopped) updateCountdown();
    });

    deleteButton.addEventListener('click', async () => {
      if (!window.confirm('Delete this uploader from the server now?')) return;
      deleteButton.disabled = true;
      try {
        const response = await fetch(uploaderAction('delete'), {
          method: 'POST', headers: {'X-Upload-Delete': deleteToken}, cache: 'no-store'
        });
        if (response.ok || response.status === 410 || response.status === 404) {
          stopUploader(response.status === 404 ? 'The uploader is no longer available.' : await response.text());
        } else {
          showStatus('Could not delete the uploader (HTTP ' + response.status + ').');
        }
      } catch {
        showStatus('Could not reach the server. Refresh to check whether the uploader was deleted.');
      } finally {
        deleteButton.disabled = stopped;
      }
    });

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
      results.replaceChildren();
      picker.disabled = button.disabled = true;
      try {
        for (const file of picker.files) {
          const item = document.createElement('li');
          item.textContent = `${file.name}: Uploading…`;
          results.appendChild(item);
          try {
            const result = file.size > maxBytes ? {message: 'The file exceeds 20 MB.'} : await upload(file);
            item.textContent = `${file.name}: ${result.message}`;
            if (result.file === file.name) {
              const link = document.createElement('a');
              link.href = `./${encodeURIComponent(result.file)}?check=${Date.now()}`;
              link.target = '_blank';
              link.rel = 'noopener';
              link.textContent = 'Open installer';
              item.append(' ', link);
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
