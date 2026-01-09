<?php

/**
 * MCP connector manifest & config helpers (portable)
 * - Manifest 可来自外部 JSON（可用于 marketplace）
 * - 默认提供 GitHub/Amap 示例
 */

/**
 * 加载 MCP manifest
 *
 * @param string|null $manifestFile 自定义 manifest 路径（可选）
 * @return array connectorId => connectorDef
 */
function mola_mcp_manifest($manifestFile = null) {
    $manifestFile = $manifestFile ?: (__DIR__ . '/mcp_marketplace.json');
    if (is_string($manifestFile) && file_exists($manifestFile)) {
        $data = json_decode(file_get_contents($manifestFile), true);
        if (is_array($data) && isset($data['connectors']) && is_array($data['connectors'])) {
            $out = [];
            foreach ($data['connectors'] as $id => $c) {
                if (!is_string($id) || $id === '' || !is_array($c)) {
                    continue;
                }
                $out[$id] = [
                    'id' => $c['id'] ?? $id,
                    'title' => $c['title'] ?? $id,
                    'transport_recommended' => $c['transport_recommended'] ?? ($c['transport'] ?? 'http'),
                    'transports' => (isset($c['transports']) && is_array($c['transports']) && !empty($c['transports']))
                        ? $c['transports']
                        : [$c['transport_recommended'] ?? ($c['transport'] ?? 'http')],
                    'config_defaults' => (isset($c['config_defaults']) && is_array($c['config_defaults'])) ? $c['config_defaults'] : [],
                    'auth' => (isset($c['auth']) && is_array($c['auth'])) ? $c['auth'] : ['required' => false, 'type' => 'none', 'fields' => []]
                ];
            }
            if (!empty($out)) {
                return $out;
            }
        }
    }

    // fallback: 内置示例
    return [
        'github' => [
            'id' => 'github',
            'title' => 'GitHub',
            'transport_recommended' => 'http',
            'transports' => ['http'],
            'config_defaults' => [
                'url' => 'https://api.githubcopilot.com/mcp/readonly',
                'headers' => [
                    'X-MCP-Toolsets' => 'repos',
                    'X-MCP-Readonly' => 'true'
                ],
                'auth_type' => 'bearer'
            ],
            'auth' => [
                'required' => true,
                'type' => 'bearer',
                'fields' => [
                    'pat' => [
                        'label' => 'GitHub PAT',
                        'required' => true
                    ]
                ]
            ]
        ],
        'amap' => [
            'id' => 'amap',
            'title' => 'Amap',
            'transport_recommended' => 'http',
            'transports' => ['http', 'sse'],
            'config_defaults' => [
                'http_url' => 'https://mcp.amap.com/mcp',
                'sse_url' => 'https://mcp.amap.com/sse',
                'auth_type' => 'query'
            ],
            'auth' => [
                'required' => false,
                'type' => 'query',
                'fields' => []
            ]
        ]
    ];
}

function mola_mcp_mask_secret($value) {
    if (!is_string($value)) {
        return null;
    }
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    $len = strlen($value);
    if ($len <= 8) {
        return str_repeat('*', $len);
    }
    return substr($value, 0, 4) . '****' . substr($value, -4);
}

function mola_mcp_sanitize_credentials($credentials) {
    $out = [
        'has_credentials' => false,
        'credentials_masked' => (object)[]
    ];
    if (!is_array($credentials) || empty($credentials)) {
        return $out;
    }
    $masked = [];
    foreach ($credentials as $k => $v) {
        if (!is_string($k)) {
            continue;
        }
        $mv = mola_mcp_mask_secret(is_string($v) ? $v : '');
        $masked[$k] = $mv;
    }
    $out['has_credentials'] = true;
    $out['credentials_masked'] = $masked;
    return $out;
}

function mola_mcp_sanitize_connector_settings($settings) {
    if (!is_array($settings)) {
        $settings = [];
    }

    $enabled = isset($settings['enabled']) ? (bool)$settings['enabled'] : false;
    $transport = isset($settings['transport']) && is_string($settings['transport']) ? $settings['transport'] : null;
    $config = isset($settings['config']) && is_array($settings['config']) ? $settings['config'] : (object)[];

    $credInfo = mola_mcp_sanitize_credentials($settings['credentials'] ?? null);

    return [
        'enabled' => $enabled,
        'transport' => $transport,
        'config' => $config,
        'has_credentials' => $credInfo['has_credentials'],
        'credentials_masked' => $credInfo['credentials_masked']
    ];
}

function mola_mcp_deep_merge($base, $override) {
    if (!is_array($base)) {
        $base = [];
    }
    if (!is_array($override)) {
        return $base;
    }
    foreach ($override as $k => $v) {
        if (is_array($v) && isset($base[$k]) && is_array($base[$k])) {
            $base[$k] = mola_mcp_deep_merge($base[$k], $v);
            continue;
        }
        $base[$k] = $v;
    }
    return $base;
}

function mola_mcp_default_user_connector_settings($connectorId, $manifestFile = null) {
    $manifest = mola_mcp_manifest($manifestFile);
    $m = $manifest[$connectorId] ?? null;
    if (!is_array($m)) {
        return null;
    }

    return [
        'enabled' => false,
        'transport' => $m['transport_recommended'] ?? null,
        'config' => $m['config_defaults'] ?? [],
        'credentials' => []
    ];
}

function mola_mcp_effective_user_connector_settings($userMcp, $connectorId, $manifestFile = null) {
    $defaults = mola_mcp_default_user_connector_settings($connectorId, $manifestFile);
    if ($defaults === null) {
        return null;
    }

    $userCfg = [];
    if (is_array($userMcp) && isset($userMcp['connectors'][$connectorId]) && is_array($userMcp['connectors'][$connectorId])) {
        $userCfg = $userMcp['connectors'][$connectorId];
    }

    return mola_mcp_deep_merge($defaults, $userCfg);
}

function mola_mcp_validate_connector_patch($connectorId, $patch, $allowCredentials, $manifestFile = null) {
    if (!is_array($patch)) {
        return [false, 'Invalid patch'];
    }
    $manifest = mola_mcp_manifest($manifestFile);
    $m = $manifest[$connectorId] ?? null;
    if (!is_array($m)) {
        return [false, 'Unknown connector'];
    }

    $allowedKeys = ['enabled' => true, 'transport' => true, 'config' => true, 'credentials' => true];
    foreach ($patch as $k => $_) {
        if (!is_string($k) || !isset($allowedKeys[$k])) {
            return [false, 'Unknown patch field'];
        }
    }

    if (isset($patch['enabled']) && !is_bool($patch['enabled'])) {
        return [false, 'enabled must be boolean'];
    }

    if (isset($patch['transport'])) {
        if (!is_string($patch['transport'])) {
            return [false, 'transport must be string'];
        }
        $allowed = $m['transports'] ?? [];
        if (!in_array($patch['transport'], $allowed, true)) {
            return [false, 'Unsupported transport'];
        }
    }

    if (isset($patch['config']) && !is_array($patch['config'])) {
        return [false, 'config must be object'];
    }

    if (isset($patch['credentials'])) {
        if (!$allowCredentials) {
            return [false, 'credentials not allowed in this scope'];
        }
        if (!is_array($patch['credentials'])) {
            return [false, 'credentials must be object'];
        }
        $fields = $m['auth']['fields'] ?? [];
        foreach ($patch['credentials'] as $k => $v) {
            if (!isset($fields[$k])) {
                return [false, 'Unknown credential field'];
            }
            if (!is_string($v) || trim($v) === '') {
                return [false, 'Credential value must be non-empty string'];
            }
            if (strlen($v) > 4096) {
                return [false, 'Credential value too long'];
            }
        }
    }

    return [true, null];
}
