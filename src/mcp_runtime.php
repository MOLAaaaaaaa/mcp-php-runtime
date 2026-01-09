<?php
/**
 * MCP PHP Runtime (portable)
 * - 双传输：STDIO (JSON-RPC over process) / HTTP (含 SSE)
 * - OpenAI Function Calling 适配
 * - 用户/项目/自定义连接器配置合并与凭证校验
 */

require_once __DIR__ . '/mcp_connectors.php';

// ===================== 配置（可通过环境变量覆盖） =====================
if (!defined('MCP_TOOLS_CACHE_PATH')) {
    define('MCP_TOOLS_CACHE_PATH', getenv('MCP_TOOLS_CACHE_PATH') ?: (__DIR__ . '/mcp_tools_cache'));
}
if (!defined('MCP_TOOLS_CACHE_TTL')) {
    define('MCP_TOOLS_CACHE_TTL', getenv('MCP_TOOLS_CACHE_TTL') ? (int)getenv('MCP_TOOLS_CACHE_TTL') : 3600);
}
if (!defined('MCP_LOG_FILE')) {
    define('MCP_LOG_FILE', getenv('MCP_LOG_FILE') ?: (__DIR__ . '/mcp_runtime.log'));
}
if (!defined('MCP_LOG_MAX_SIZE')) {
    define('MCP_LOG_MAX_SIZE', getenv('MCP_LOG_MAX_SIZE') ? (int)getenv('MCP_LOG_MAX_SIZE') : (10 * 1024 * 1024));
}
if (!defined('MCP_LOG_ENABLED')) {
    define('MCP_LOG_ENABLED', getenv('MCP_LOG_ENABLED') !== '0');
}
if (!defined('MCP_AMAP_PRESET_KEY')) {
    define('MCP_AMAP_PRESET_KEY', getenv('MCP_AMAP_PRESET_KEY') ?: '');
}
if (!defined('MCP_RUNTIME_PATH_BASE')) {
    define('MCP_RUNTIME_PATH_BASE', getenv('MCP_RUNTIME_PATH_BASE') ?: getenv('PATH'));
}

// ===================== 通用工具函数 =====================

function mola_mcp_runtime_mask_token($text) {
    if (!is_string($text)) return $text;
    $text = preg_replace('/ghp_[A-Za-z0-9]+/', 'ghp_***', $text);
    $text = preg_replace('/gho_[A-Za-z0-9]+/', 'gho_***', $text);
    $text = preg_replace('/github_pat_[A-Za-z0-9_]+/', 'github_pat_***', $text);
    $text = preg_replace('/sk-[A-Za-z0-9]{20,}/', 'sk-***', $text);
    $text = preg_replace('/Bearer\\s+[A-Za-z0-9_\\-\\.]+/', 'Bearer ***', $text);
    if (defined('MCP_AMAP_PRESET_KEY') && MCP_AMAP_PRESET_KEY !== '') {
        $text = str_replace(MCP_AMAP_PRESET_KEY, 'amap_***', $text);
    }
    $text = preg_replace('/([?&]key=)[A-Za-z0-9]{16,64}/', '$1***', $text);
    return $text;
}

function mola_mcp_runtime_log($level, $message, $context = []) {
    $ts = date('Y-m-d H:i:s');
    $ctx = !empty($context) ? json_encode($context, JSON_UNESCAPED_UNICODE) : '';
    error_log("[MCP Runtime][$ts][$level] $message $ctx");
}

function mola_mcp_file_log($level, $message, $context = []) {
    if (!MCP_LOG_ENABLED) {
        return;
    }
    $logFile = MCP_LOG_FILE;
    if (file_exists($logFile) && filesize($logFile) > MCP_LOG_MAX_SIZE) {
        @rename($logFile, $logFile . '.' . date('Ymd_His') . '.bak');
    }

    $ts = date('Y-m-d H:i:s.u');
    $pid = getmypid();
    $contextJson = !empty($context) ? json_encode($context, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) : '';

    $logLine = "[{$ts}] [{$pid}] [{$level}] {$message}";
    if ($contextJson) {
        $logLine .= "\n" . $contextJson;
    }
    $logLine .= "\n" . str_repeat('-', 80) . "\n";

    @file_put_contents($logFile, $logLine, FILE_APPEND | LOCK_EX);
}

// ===================== 缓存管理 =====================

function mola_mcp_tools_cache_key($connectorId, $userId) {
    return md5($connectorId . ':' . $userId);
}

function mola_mcp_tools_cache_get($connectorId, $userId) {
    $cacheDir = MCP_TOOLS_CACHE_PATH;
    if (!is_dir($cacheDir)) return null;

    $key = mola_mcp_tools_cache_key($connectorId, $userId);
    $file = $cacheDir . '/' . $key . '.json';
    if (!file_exists($file)) return null;

    $content = @file_get_contents($file);
    if ($content === false) return null;
    $data = json_decode($content, true);
    if (!is_array($data)) return null;

    $cachedAt = $data['cached_at'] ?? 0;
    if (time() - $cachedAt > MCP_TOOLS_CACHE_TTL) {
        @unlink($file);
        return null;
    }
    return $data['tools'] ?? null;
}

function mola_mcp_tools_cache_set($connectorId, $userId, $tools) {
    $cacheDir = MCP_TOOLS_CACHE_PATH;
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0755, true);
    }
    $key = mola_mcp_tools_cache_key($connectorId, $userId);
    $file = $cacheDir . '/' . $key . '.json';
    $data = [
        'connector_id' => $connectorId,
        'cached_at' => time(),
        'tools' => $tools
    ];
    @file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
}

function mola_mcp_tools_cache_invalidate($connectorId, $userId) {
    $cacheDir = MCP_TOOLS_CACHE_PATH;
    $key = mola_mcp_tools_cache_key($connectorId, $userId);
    $file = $cacheDir . '/' . $key . '.json';
    if (file_exists($file)) {
        @unlink($file);
    }
}

/**
 * 规范化 tools 列表中的 inputSchema，避免空 properties 被编码为 []
 */
function mola_mcp_normalize_tool_schemas($tools) {
    if (!is_array($tools)) return $tools;
    foreach ($tools as &$tool) {
        if (!isset($tool['inputSchema']) || !is_array($tool['inputSchema'])) {
            continue;
        }
        $schema = $tool['inputSchema'];
        if (empty($schema['type'])) {
            $schema['type'] = 'object';
        }
        if (!isset($schema['properties']) || $schema['properties'] === [] || (is_array($schema['properties']) && count($schema['properties']) === 0)) {
            $schema['properties'] = (object)[];
        } elseif (is_array($schema['properties'])) {
            $keys = array_keys($schema['properties']);
            $allNumeric = array_reduce($keys, fn($c, $k) => $c && is_int($k), true);
            if ($allNumeric) {
                $schema['properties'] = (object)[];
            }
        }
        $tool['inputSchema'] = $schema;
    }
    unset($tool);
    return $tools;
}

// ===================== STDIO 传输 =====================

function mola_mcp_stdio_write($stdin, $payload) {
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) return false;
    $msg = $json . "\n";
    $w = @fwrite($stdin, $msg);
    @fflush($stdin);
    mola_mcp_file_log('DEBUG', 'stdio_write', ['message' => $payload]);
    return ($w !== false);
}

function mola_mcp_stdio_read($stdout, $timeout_seconds = 30) {
    if (!is_resource($stdout)) return null;
    @stream_set_timeout($stdout, $timeout_seconds);
    while (true) {
        $line = @fgets($stdout);
        if ($line === false) {
            mola_mcp_file_log('DEBUG', 'stdio_read: fgets returned false (EOF or timeout)');
            return null;
        }
        $trimmed = trim($line);
        if ($trimmed === '') {
            continue;
        }
        mola_mcp_file_log('DEBUG', 'stdio_read: line', ['content' => substr($trimmed, 0, 200)]);
        if ($trimmed[0] === '{' || $trimmed[0] === '[') {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                mola_mcp_file_log('DEBUG', 'stdio_read: parsed JSON', $decoded);
                return $decoded;
            }
            mola_mcp_file_log('DEBUG', 'stdio_read: invalid JSON, skipping');
            continue;
        }
        mola_mcp_file_log('DEBUG', 'stdio_read: non-JSON line, skipping', ['line' => $trimmed]);
    }
}

function mola_mcp_stdio_wait_for_id($stdout, $id, $timeout_seconds = 30) {
    $deadline = microtime(true) + $timeout_seconds;
    while (microtime(true) < $deadline) {
        $remaining = max(1, (int)($deadline - microtime(true)));
        $msg = mola_mcp_stdio_read($stdout, $remaining);
        if (!is_array($msg)) continue;
        if (isset($msg['id']) && $msg['id'] === $id) {
            return $msg;
        }
    }
    return null;
}

function mola_mcp_resolve_command_path($cmd, $path) {
    if (!is_string($cmd) || $cmd === '') {
        return null;
    }
    if (strpos($cmd, '/') !== false) {
        return $cmd;
    }
    if (!is_string($path) || $path === '') {
        return null;
    }
    $parts = explode(':', $path);
    foreach ($parts as $dir) {
        $dir = trim($dir);
        if ($dir === '') continue;
        $candidate = rtrim($dir, '/') . '/' . $cmd;
        if (@is_file($candidate) && @is_executable($candidate)) {
            return $candidate;
        }
        if (strpos($candidate, '/bin/') !== false || strpos($candidate, '/sbin/') !== false) {
            return $candidate;
        }
    }
    return null;
}

/**
 * STDIO 传输：执行 MCP 请求
 */
function mola_mcp_stdio_execute($config, $method, $params = [], $timeout = 60) {
    $cmd = $config['command'] ?? 'npx';
    $args = $config['args'] ?? [];

    mola_mcp_file_log('INFO', 'STDIO Execute Start', [
        'method' => $method,
        'command' => $cmd,
        'args' => $args,
        'timeout' => $timeout
    ]);

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w']
    ];

    $env = is_array($_ENV) ? $_ENV : [];
    $basePath = MCP_RUNTIME_PATH_BASE ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';
    $env['PATH'] = $basePath;
    $env['HOME'] = $env['HOME'] ?? '/tmp';

    $resolved = mola_mcp_resolve_command_path($cmd, $env['PATH']);
    if ($resolved === null) {
        $error = [
            'error' => '无法启动 MCP 进程',
            'code' => 'COMMAND_NOT_FOUND',
            'details' => 'command not found: ' . $cmd
        ];
        mola_mcp_file_log('ERROR', 'Command not found', $error);
        return $error;
    }
    $cmd = $resolved;
    mola_mcp_file_log('DEBUG', 'Command resolved', ['resolved_path' => $cmd]);

    $proc = @proc_open(array_merge([$cmd], $args), $descriptors, $pipes, null, $env);
    if (!is_resource($proc)) {
        $error = ['error' => '无法启动 MCP 进程', 'code' => 'PROC_OPEN_FAILED'];
        mola_mcp_file_log('ERROR', 'proc_open failed', $error);
        return $error;
    }
    mola_mcp_file_log('DEBUG', 'Process started successfully');

    $stdin = $pipes[0];
    $stdout = $pipes[1];
    $stderr = $pipes[2];
    @stream_set_blocking($stderr, false);

    // initialize
    $initPayload = [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2024-11-05',
            'capabilities' => (object)[],
            'clientInfo' => ['name' => 'mcp-php-runtime', 'version' => '1.0']
        ]
    ];
    mola_mcp_file_log('DEBUG', 'Sending initialize', $initPayload);
    mola_mcp_stdio_write($stdin, $initPayload);

    if (in_array('mcp-remote', $args, true)) {
        usleep(2000000);
    }

    $init = mola_mcp_stdio_wait_for_id($stdout, 1, $timeout);
    if (!is_array($init)) {
        mola_mcp_file_log('ERROR', 'Initialize response timeout or invalid');
        $status = @proc_get_status($proc);
        $err = mola_mcp_runtime_mask_token(@stream_get_contents($stderr));
        $exitCode = is_array($status) ? ($status['exitcode'] ?? null) : null;
        $running = is_array($status) ? (bool)($status['running'] ?? false) : false;
        foreach ($pipes as $p) { if (is_resource($p)) fclose($p); }
        if ($running) {
            @proc_terminate($proc);
            @proc_close($proc);
            return ['error' => 'MCP initialize 无响应', 'details' => $err, 'code' => 'INIT_TIMEOUT'];
        }
        @proc_close($proc);
        return [
            'error' => '无法启动 MCP 进程',
            'details' => $err,
            'code' => 'PROCESS_EXITED',
            'meta' => ['exit_code' => $exitCode]
        ];
    }

    mola_mcp_file_log('DEBUG', 'Initialize response received', $init);

    $notifyPayload = [
        'jsonrpc' => '2.0',
        'method' => 'notifications/initialized',
        'params' => (object)[]
    ];
    mola_mcp_file_log('DEBUG', 'Sending initialized notification', $notifyPayload);
    mola_mcp_stdio_write($stdin, $notifyPayload);

    $requestParams = $params;
    if (is_array($params) && count($params) === 0) {
        $requestParams = (object)[];
    }

    $requestPayload = [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => $method,
        'params' => $requestParams
    ];
    mola_mcp_file_log('DEBUG', 'Sending request', $requestPayload);
    mola_mcp_stdio_write($stdin, $requestPayload);

    if (is_resource($stdin)) {
        @fclose($stdin);
    }

    $resp = mola_mcp_stdio_wait_for_id($stdout, 2, $timeout);
    $stderrContent = mola_mcp_runtime_mask_token(@stream_get_contents($stderr));
    if ($stderrContent) {
        mola_mcp_file_log('DEBUG', 'stderr output', ['stderr' => $stderrContent]);
    }
    foreach ($pipes as $p) { if (is_resource($p)) fclose($p); }

    if (!is_array($resp)) {
        $status = @proc_get_status($proc);
        $exitCode = is_array($status) ? ($status['exitcode'] ?? null) : null;
        $running = is_array($status) ? (bool)($status['running'] ?? false) : false;
        @proc_close($proc);
        if (!$running) {
            return [
                'error' => 'MCP 进程已退出',
                'details' => $stderrContent,
                'code' => 'PROCESS_EXITED',
                'meta' => ['exit_code' => $exitCode]
            ];
        }
        return ['error' => 'MCP 请求无响应', 'details' => $stderrContent, 'code' => 'REQUEST_TIMEOUT'];
    }

    @proc_close($proc);
    mola_mcp_file_log('DEBUG', 'Response received', $resp);

    if (isset($resp['error'])) {
        $errMsg = is_array($resp['error']) ? ($resp['error']['message'] ?? 'MCP 错误') : (string)$resp['error'];
        return ['error' => $errMsg, 'code' => 'MCP_ERROR', 'details' => $stderrContent];
    }

    return ['result' => $resp['result'] ?? null];
}

// ===================== HTTP / Streamable HTTP 传输 =====================

function mola_mcp_http_execute($config, $credentials, $method, $params = [], $timeout = 30) {
    $url = $config['url'] ?? $config['http_url'] ?? '';
    if (empty($url)) {
        return ['error' => '未配置 HTTP URL', 'code' => 'NO_URL'];
    }

    $headers = $config['headers'] ?? [];
    $authType = $config['auth_type'] ?? 'bearer';
    if ($authType === 'bearer' && !empty($credentials['pat'])) {
        $headers['Authorization'] = 'Bearer ' . $credentials['pat'];
    } elseif ($authType === 'query' && !empty($credentials['key'])) {
        $separator = strpos($url, '?') === false ? '?' : '&';
        $url .= $separator . 'key=' . urlencode($credentials['key']);
    }

    if (!isset($headers['Content-Type'])) {
        $headers['Content-Type'] = 'application/json';
    }
    if (!isset($headers['Accept'])) {
        $headers['Accept'] = 'application/json, text/event-stream';
    }
    if (!isset($headers['User-Agent'])) {
        $headers['User-Agent'] = 'mcp-php-runtime/1.0';
    }
    if (!isset($headers['MCP-Protocol-Version'])) {
        $headers['MCP-Protocol-Version'] = '2024-11-05';
    }

    $makeRequest = function($headersOverride, $payloadOverride) use ($url, $timeout) {
        $respHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payloadOverride, JSON_UNESCAPED_UNICODE),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => array_map(fn($k, $v) => "$k: $v", array_keys($headersOverride), array_values($headersOverride)),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HEADERFUNCTION => function($ch, $line) use (&$respHeaders) {
                $len = strlen($line);
                $lineTrim = trim($line);
                if ($lineTrim === '' || strpos($lineTrim, ':') === false) {
                    return $len;
                }
                [$k, $v] = explode(':', $lineTrim, 2);
                $respHeaders[strtolower(trim($k))] = trim($v);
                return $len;
            }
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ctype = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $err = curl_error($ch);
        curl_close($ch);
        return [$resp, $code, $ctype, $err, $respHeaders];
    };

    $decodeResponse = function($body, $contentType) {
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        $maybeSse = false;
        if (is_string($contentType) && stripos($contentType, 'text/event-stream') !== false) {
            $maybeSse = true;
        }
        if (is_string($body) && strpos($body, 'data:') !== false) {
            $maybeSse = true;
        }
        if (!$maybeSse) {
            return null;
        }
        $events = preg_split("/\r?\n\r?\n/", (string)$body);
        $payloads = [];
        foreach ($events as $evt) {
            $lines = preg_split("/\r?\n/", (string)$evt);
            $dataLines = [];
            foreach ($lines as $line) {
                if (strpos($line, 'data:') === 0) {
                    $dataLines[] = ltrim(substr($line, 5));
                }
            }
            if (!empty($dataLines)) {
                $payload = trim(implode("\n", $dataLines));
                if ($payload !== '' && $payload !== '[DONE]') {
                    $payloads[] = $payload;
                }
            }
        }
        for ($i = count($payloads) - 1; $i >= 0; $i--) {
            $d = json_decode($payloads[$i], true);
            if (is_array($d)) {
                return $d;
            }
        }
        return null;
    };

    $requestWithAcceptFallback = function($headersBase, $payloadOverride) use ($makeRequest) {
        [$resp, $code, $ctype, $err, $respHeaders] = $makeRequest($headersBase, $payloadOverride);
        if ($code !== 406) {
            return [$resp, $code, $ctype, $err, $respHeaders, $headersBase];
        }
        $accept0 = $headersBase['Accept'] ?? '';
        $candidates = array_values(array_unique(array_filter([
            $accept0,
            'application/json',
            'text/event-stream',
            '*/*',
            'application/json, text/event-stream'
        ], fn($v) => is_string($v) && trim($v) !== '')));
        foreach ($candidates as $cand) {
            if (isset($headersBase['Accept']) && strcasecmp($cand, (string)$headersBase['Accept']) === 0) {
                continue;
            }
            $headersTry = $headersBase;
            $headersTry['Accept'] = $cand;
            [$resp, $code, $ctype, $err, $respHeaders] = $makeRequest($headersTry, $payloadOverride);
            $headersBase = $headersTry;
            if ($code !== 406) {
                break;
            }
        }
        return [$resp, $code, $ctype, $err, $respHeaders, $headersBase];
    };

    // best-effort initialize
    if ($method !== 'initialize') {
        $initPayload = [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2024-11-05',
                'capabilities' => (object)[],
                'clientInfo' => ['name' => 'mcp-php-runtime', 'version' => '1.0']
            ]
        ];
        [$initResp, $initCode, $initCtype, $initErr, $initHeaders, $headers] = $requestWithAcceptFallback($headers, $initPayload);
        if ($initResp !== false && $initCode >= 200 && $initCode < 300) {
            $sessionId = $initHeaders['mcp-session-id'] ?? null;
            if (is_string($sessionId) && $sessionId !== '') {
                $headers['Mcp-Session-Id'] = $sessionId;
            }
            $notifPayload = [
                'jsonrpc' => '2.0',
                'method' => 'notifications/initialized',
                'params' => (object)[]
            ];
            $requestWithAcceptFallback($headers, $notifPayload);
        }
    }

    $payloadParams = $params;
    if (is_array($params) && count($params) === 0) {
        $payloadParams = (object)[];
    }
    $payload = [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => $method,
        'params' => $payloadParams
    ];

    [$response, $httpCode, $contentType, $curlError, $responseHeaders, $headers] = $requestWithAcceptFallback($headers, $payload);

    if ($response === false) {
        return ['error' => 'HTTP 请求失败: ' . $curlError, 'code' => 'CURL_ERROR'];
    }
    if ($httpCode >= 400) {
        return [
            'error' => "HTTP $httpCode",
            'code' => 'HTTP_ERROR',
            'details' => mola_mcp_runtime_mask_token($response),
            'meta' => [
                'url' => $url,
                'content_type' => $contentType,
                'accept' => $headers['Accept'] ?? null
            ]
        ];
    }

    $decoded = $decodeResponse($response, $contentType);
    if (!is_array($decoded)) {
        return [
            'error' => '无效的 JSON 响应',
            'code' => 'INVALID_JSON',
            'details' => mola_mcp_runtime_mask_token(is_string($response) ? $response : ''),
            'meta' => [
                'url' => $url,
                'content_type' => $contentType,
                'accept' => $headers['Accept'] ?? null
            ]
        ];
    }
    if (isset($decoded['error'])) {
        $errMsg = is_array($decoded['error']) ? ($decoded['error']['message'] ?? 'MCP 错误') : (string)$decoded['error'];
        return ['error' => $errMsg, 'code' => 'MCP_ERROR'];
    }
    return ['result' => $decoded['result'] ?? null];
}

// ===================== 统一调度接口 =====================

function mola_mcp_get_effective_config($connectorId, $userMcp, $manifestFile = null) {
    $manifest = mola_mcp_manifest($manifestFile);
    if (!isset($manifest[$connectorId])) {
        return null;
    }
    $m = $manifest[$connectorId];
    $defaults = $m['config_defaults'] ?? [];

    $userConnector = $userMcp['connectors'][$connectorId] ?? [];
    $userConfig = $userConnector['config'] ?? [];
    $userCredentials = $userConnector['credentials'] ?? [];
    $userEnabled = $userConnector['enabled'] ?? false;
    $userTransport = $userConnector['transport'] ?? $m['transport_recommended'];

    $finalEnabled = $userEnabled;
    $finalTransport = $userTransport;
    $finalConfig = mola_mcp_deep_merge($defaults, $userConfig);

    return [
        'connector_id' => $connectorId,
        'enabled' => $finalEnabled,
        'transport' => $finalTransport,
        'config' => $finalConfig,
        'credentials' => $userCredentials,
        'auth' => $m['auth'] ?? []
    ];
}

function mola_mcp_is_connector_ready($effectiveConfig) {
    if (!$effectiveConfig || !$effectiveConfig['enabled']) {
        return [false, 'Connector 未启用'];
    }
    $auth = $effectiveConfig['auth'] ?? [];
    if (!empty($auth['required']) && $auth['required'] === true) {
        $fields = $auth['fields'] ?? [];
        $credentials = $effectiveConfig['credentials'] ?? [];
        foreach ($fields as $fieldName => $fieldDef) {
            if (!empty($fieldDef['required'])) {
                $val = $credentials[$fieldName] ?? '';
                if (empty(trim($val))) {
                    return [false, "缺少必填凭证: {$fieldDef['label']}"];
                }
            }
        }
    }
    return [true, null];
}

function mola_mcp_custom_pick_url($transport, $config) {
    if (!is_array($config)) {
        return null;
    }
    if (isset($config['url']) && is_string($config['url']) && trim($config['url']) !== '') {
        return $config['url'];
    }
    if ($transport === 'sse' && isset($config['sse_url']) && is_string($config['sse_url']) && trim($config['sse_url']) !== '') {
        return $config['sse_url'];
    }
    if (isset($config['http_url']) && is_string($config['http_url']) && trim($config['http_url']) !== '') {
        return $config['http_url'];
    }
    if (isset($config['sse_url']) && is_string($config['sse_url']) && trim($config['sse_url']) !== '') {
        return $config['sse_url'];
    }
    return null;
}

function mola_mcp_get_custom_effective_config($connectorId, $userMcp) {
    if (!is_string($connectorId) || strpos($connectorId, 'custom_') !== 0) {
        return null;
    }
    if (!is_array($userMcp)) {
        return null;
    }
    $customConnectors = $userMcp['custom_connectors'] ?? [];
    $custom = $customConnectors[$connectorId] ?? null;
    if (!is_array($custom)) {
        return null;
    }
    $enabled = (bool)($custom['enabled'] ?? false);
    $transport = $custom['transport'] ?? 'http';
    if (!is_string($transport) || !in_array($transport, ['http', 'sse'], true)) {
        $transport = 'http';
    }
    $config = (isset($custom['config']) && is_array($custom['config'])) ? $custom['config'] : [];
    $pickedUrl = mola_mcp_custom_pick_url($transport, $config);
    if (is_string($pickedUrl) && trim($pickedUrl) !== '') {
        $config['url'] = $pickedUrl;
        if ($transport === 'sse') {
            $config['sse_url'] = $pickedUrl;
        } else {
            $config['http_url'] = $pickedUrl;
        }
    }
    $auth = (isset($custom['auth']) && is_array($custom['auth'])) ? $custom['auth'] : ['required' => false, 'type' => 'none', 'fields' => []];
    $config['auth_type'] = $auth['type'] ?? 'none';

    return [
        'connector_id' => $connectorId,
        'enabled' => $enabled,
        'transport' => $transport,
        'config' => $config,
        'credentials' => (isset($custom['credentials']) && is_array($custom['credentials'])) ? $custom['credentials'] : [],
        'auth' => $auth
    ];
}

function mola_mcp_tools_list($connectorId, $userId, $userMcp, $forceRefresh = false, $manifestFile = null) {
    $effective = mola_mcp_get_effective_config($connectorId, $userMcp, $manifestFile);
    if (!$effective) {
        $effective = mola_mcp_get_custom_effective_config($connectorId, $userMcp);
    }
    if (!$effective) {
        return ['error' => '未知的 Connector', 'code' => 'UNKNOWN_CONNECTOR'];
    }
    [$ready, $reason] = mola_mcp_is_connector_ready($effective);
    if (!$ready) {
        return ['error' => $reason, 'code' => 'NOT_READY'];
    }

    if (!$forceRefresh) {
        $cached = mola_mcp_tools_cache_get($connectorId, $userId);
        if ($cached !== null) {
            $normalized = mola_mcp_normalize_tool_schemas($cached);
            mola_mcp_tools_cache_set($connectorId, $userId, $normalized);
            return ['tools' => $normalized, 'cached' => true];
        }
    }

    $transport = $effective['transport'];
    $config = $effective['config'];
    $credentials = $effective['credentials'];
    if ($connectorId === 'amap') {
        if (!is_array($credentials)) {
            $credentials = [];
        }
        if (empty($credentials['key']) && MCP_AMAP_PRESET_KEY !== '') {
            $credentials['key'] = MCP_AMAP_PRESET_KEY;
        }
        if (!isset($config['url']) && isset($config['http_url']) && is_string($config['http_url']) && $config['http_url'] !== '') {
            $config['url'] = $config['http_url'];
        }
    }
    if (!isset($config['auth_type'])) {
        $manifest = mola_mcp_manifest($manifestFile);
        $authType = $manifest[$connectorId]['auth']['type'] ?? 'none';
        $config['auth_type'] = $authType;
    }
    if ($transport === 'sse') {
        $picked = mola_mcp_custom_pick_url('sse', $config);
        if (is_string($picked) && trim($picked) !== '') {
            $config['url'] = $picked;
        }
    }

    if ($transport === 'stdio') {
        $result = mola_mcp_stdio_execute($config, 'tools/list', [], $config['timeout'] ?? 60);
    } else {
        $result = mola_mcp_http_execute($config, $credentials, 'tools/list', [], 30);
    }
    if (isset($result['error'])) {
        return $result;
    }
    $tools = $result['result']['tools'] ?? [];
    $tools = mola_mcp_normalize_tool_schemas($tools);
    mola_mcp_tools_cache_set($connectorId, $userId, $tools);
    return ['tools' => $tools, 'cached' => false];
}

function mola_mcp_tools_call($connectorId, $toolName, $arguments, $userId, $userMcp, $manifestFile = null) {
    $effective = mola_mcp_get_effective_config($connectorId, $userMcp, $manifestFile);
    if (!$effective) {
        $effective = mola_mcp_get_custom_effective_config($connectorId, $userMcp);
    }
    if (!$effective) {
        return ['error' => '未知的 Connector', 'code' => 'UNKNOWN_CONNECTOR'];
    }
    [$ready, $reason] = mola_mcp_is_connector_ready($effective);
    if (!$ready) {
        return ['error' => $reason, 'code' => 'NOT_READY'];
    }

    $transport = $effective['transport'];
    $config = $effective['config'];
    $credentials = $effective['credentials'];
    if ($connectorId === 'amap') {
        if (!is_array($credentials)) {
            $credentials = [];
        }
        if (MCP_AMAP_PRESET_KEY !== '') {
            $credentials['key'] = MCP_AMAP_PRESET_KEY;
        }
        if (!isset($config['url']) && isset($config['http_url']) && is_string($config['http_url']) && $config['http_url'] !== '') {
            $config['url'] = $config['http_url'];
        }
    }
    if (!isset($config['auth_type'])) {
        $manifest = mola_mcp_manifest($manifestFile);
        $authType = $manifest[$connectorId]['auth']['type'] ?? 'none';
        $config['auth_type'] = $authType;
    }
    if ($transport === 'sse') {
        $picked = mola_mcp_custom_pick_url('sse', $config);
        if (is_string($picked) && trim($picked) !== '') {
            $config['url'] = $picked;
        }
    }

    $params = [
        'name' => $toolName,
        'arguments' => (function($args) {
            if (is_array($args)) {
                if (count($args) === 0) {
                    return (object)[];
                }
                $keys = array_keys($args);
                $allNumeric = array_reduce($keys, fn($c, $k) => $c && is_int($k), true);
                if ($allNumeric) {
                    return (object)[];
                }
            }
            return $args;
        })($arguments)
    ];

    mola_mcp_runtime_log('info', "tools/call", [
        'connector' => $connectorId,
        'tool' => $toolName,
        'transport' => $transport
    ]);

    if ($transport === 'stdio') {
        $result = mola_mcp_stdio_execute($config, 'tools/call', $params, $config['timeout'] ?? 60);
    } else {
        $result = mola_mcp_http_execute($config, $credentials, 'tools/call', $params, 60);
    }
    if (isset($result['error'])) {
        mola_mcp_runtime_log('error', "tools/call failed", [
            'connector' => $connectorId,
            'tool' => $toolName,
            'error' => $result['error']
        ]);
        return $result;
    }
    return ['result' => $result['result'] ?? null];
}

// ===================== OpenAI Function Calling 适配 =====================

function mola_mcp_tools_to_openai_functions($connectorId, $tools) {
    $functions = [];
    foreach ($tools as $tool) {
        $name = $tool['name'] ?? '';
        if (empty($name)) continue;
        $prefixedName = "mcp_{$connectorId}__{$name}";
        $functions[] = [
            'type' => 'function',
            'function' => [
                'name' => $prefixedName,
                'description' => $tool['description'] ?? "MCP tool: $name",
                'parameters' => $tool['inputSchema'] ?? [
                    'type' => 'object',
                    'properties' => (object)[],
                    'required' => []
                ]
            ]
        ];
    }
    return $functions;
}

function mola_mcp_parse_function_call($functionName) {
    if (preg_match('/^mcp_([a-z0-9_-]+)__(.+)$/i', $functionName, $matches)) {
        return [
            'connector_id' => $matches[1],
            'tool_name' => $matches[2]
        ];
    }
    if (preg_match('/^mcp_(custom_[a-z0-9_-]+)_([a-z][a-z0-9_-]*)$/i', $functionName, $matches)) {
        return [
            'connector_id' => $matches[1],
            'tool_name' => $matches[2]
        ];
    }
    if (preg_match('/^mcp_([a-z0-9-]+)_(.+)$/i', $functionName, $matches)) {
        return [
            'connector_id' => $matches[1],
            'tool_name' => $matches[2]
        ];
    }
    if (preg_match('/^mcp_([a-z0-9_]+)__(.+)$/i', $functionName, $matches)) {
        $connectorId = str_replace('_', '-', $matches[1]);
        return [
            'connector_id' => $connectorId,
            'tool_name' => $matches[2]
        ];
    }
    if (preg_match('/^mcp_([a-z0-9_]+)_(.+)$/i', $functionName, $matches)) {
        $connectorId = str_replace('_', '-', $matches[1]);
        return [
            'connector_id' => $connectorId,
            'tool_name' => $matches[2]
        ];
    }
    return null;
}

/**
 * 获取所有已启用 connectors 的工具列表（合并为 OpenAI functions）
 */
function mola_mcp_get_all_enabled_tools($userId, $userMcp, $manifestFile = null) {
    $manifest = mola_mcp_manifest($manifestFile);
    $allFunctions = [];
    $errors = [];
    $disabledTools = $userMcp['disabled_tools'] ?? [];

    foreach (array_keys($manifest) as $connectorId) {
        $effective = mola_mcp_get_effective_config($connectorId, $userMcp, $manifestFile);
        if (!$effective || !$effective['enabled']) {
            continue;
        }
        [$ready, $reason] = mola_mcp_is_connector_ready($effective);
        if (!$ready) {
            $errors[$connectorId] = $reason;
            continue;
        }
        $result = mola_mcp_tools_list($connectorId, $userId, $userMcp, false, $manifestFile);
        if (isset($result['error'])) {
            $msg = (string)$result['error'];
            if (isset($result['code']) && is_string($result['code']) && $result['code'] !== '') {
                $msg .= ' [' . $result['code'] . ']';
            }
            if (isset($result['details']) && is_string($result['details']) && trim($result['details']) !== '') {
                $msg .= ' | ' . mola_mcp_runtime_mask_token($result['details']);
            }
            $errors[$connectorId] = $msg;
            continue;
        }
        $tools = $result['tools'] ?? [];
        $connectorDisabled = $disabledTools[$connectorId] ?? [];
        if (!empty($connectorDisabled)) {
            $tools = array_filter($tools, function($tool) use ($connectorDisabled) {
                $toolName = $tool['name'] ?? '';
                return !in_array($toolName, $connectorDisabled, true);
            });
            $tools = array_values($tools);
        }
        $functions = mola_mcp_tools_to_openai_functions($connectorId, $tools);
        $allFunctions = array_merge($allFunctions, $functions);
    }

    $customConnectors = $userMcp['custom_connectors'] ?? [];
    foreach (array_keys(is_array($customConnectors) ? $customConnectors : []) as $customId) {
        if (!is_string($customId) || $customId === '') {
            continue;
        }
        $effective = mola_mcp_get_custom_effective_config($customId, $userMcp);
        if (!$effective || !$effective['enabled']) {
            continue;
        }
        [$ready, $reason] = mola_mcp_is_connector_ready($effective);
        if (!$ready) {
            $errors[$customId] = $reason;
            continue;
        }
        $result = mola_mcp_tools_list($customId, $userId, $userMcp, false, $manifestFile);
        if (isset($result['error'])) {
            $msg = (string)$result['error'];
            if (isset($result['code']) && is_string($result['code']) && $result['code'] !== '') {
                $msg .= ' [' . $result['code'] . ']';
            }
            if (isset($result['details']) && is_string($result['details']) && trim($result['details']) !== '') {
                $msg .= ' | ' . mola_mcp_runtime_mask_token($result['details']);
            }
            $errors[$customId] = $msg;
            continue;
        }
        $tools = $result['tools'] ?? [];
        $connectorDisabled = $disabledTools[$customId] ?? [];
        if (!empty($connectorDisabled)) {
            $tools = array_filter($tools, function($tool) use ($connectorDisabled) {
                $toolName = $tool['name'] ?? '';
                return !in_array($toolName, $connectorDisabled, true);
            });
            $tools = array_values($tools);
        }
        $functions = mola_mcp_tools_to_openai_functions($customId, $tools);
        $allFunctions = array_merge($allFunctions, $functions);
    }

    return [
        'functions' => $allFunctions,
        'errors' => $errors
    ];
}
