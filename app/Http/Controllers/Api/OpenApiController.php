<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Route;

class OpenApiController extends Controller
{
    public function spec()
    {
        $paths = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (!str_starts_with($uri, 'api/') || $uri === 'api/openapi.json') {
                continue;
            }

            $openApiPath = '/' . ltrim(substr($uri, 4), '/');
            $methods = array_values(array_diff($route->methods(), ['HEAD', 'OPTIONS']));
            $middlewares = $route->gatherMiddleware();
            $requiresAuth = in_array('auth:sanctum', $middlewares, true);

            $roleNote = '';
            foreach ($middlewares as $mw) {
                if (is_string($mw) && str_starts_with($mw, 'role:')) {
                    $roleNote = ' [Roles: ' . substr($mw, 5) . ']';
                }
            }

            $segment = explode('/', ltrim($openApiPath, '/'))[0] ?? 'General';
            $tag = ucwords(str_replace('-', ' ', $segment));

            preg_match_all('/\{([^}]+)\}/', $openApiPath, $matches);
            $parameters = [];
            foreach ($matches[1] as $paramName) {
                $parameters[] = [
                    'name'     => $paramName,
                    'in'       => 'path',
                    'required' => true,
                    'schema'   => ['type' => 'string'],
                ];
            }

            foreach ($methods as $method) {
                $lower = strtolower($method);
                $actionName = $route->getActionName();
                $summary = str_contains($actionName, '@')
                    ? class_basename(explode('@', $actionName)[0]) . '::' . explode('@', $actionName)[1]
                    : $openApiPath;

                $operation = [
                    'tags'        => [$tag],
                    'summary'     => $summary . $roleNote,
                    'responses'   => [
                        '200' => ['description' => 'Success'],
                        '401' => ['description' => 'Unauthenticated'],
                        '403' => ['description' => 'Forbidden'],
                        '422' => ['description' => 'Validation Error'],
                    ],
                ];

                if (!empty($parameters)) {
                    $operation['parameters'] = $parameters;
                }

                if ($requiresAuth) {
                    $operation['security'] = [['bearerAuth' => []]];
                }

                if (in_array($lower, ['post', 'put', 'patch'], true)) {
                    $operation['requestBody'] = [
                        'required' => false,
                        'content'  => [
                            'application/json' => [
                                'schema' => ['type' => 'object'],
                            ],
                        ],
                    ];
                }

                $paths[$openApiPath][$lower] = $operation;
            }
        }

        ksort($paths);

        return response()->json([
            'openapi' => '3.0.3',
            'info'    => [
                'title'       => 'NalaSeva API V2',
                'version'     => '2.0.0',
                'description' => 'Dokumentasi interaktif REST API Sistem Manajemen Layanan & Antrean Puskesmas NalaSeva V2.',
            ],
            'servers' => [
                ['url' => url('/api'), 'description' => 'Active Server'],
            ],
            'components' => [
                'securitySchemes' => [
                    'bearerAuth' => [
                        'type'         => 'http',
                        'scheme'       => 'bearer',
                        'bearerFormat' => 'Sanctum Token',
                    ],
                ],
            ],
            'paths' => $paths,
        ]);
    }

    public function ui()
    {
        $specUrl = url('/api/openapi.json');
        $html = <<<HTML
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>NalaSeva API V2 — Interactive Docs</title>
    <link rel="stylesheet" href="https://unpkg.com/swagger-ui-dist@5/swagger-ui.css" />
    <style>
        body { margin: 0; background: #fafafa; }
    </style>
</head>
<body>
    <div id="swagger-ui"></div>
    <script src="https://unpkg.com/swagger-ui-dist@5/swagger-ui-bundle.js"></script>
    <script>
        window.onload = function () {
            SwaggerUIBundle({
                url: "{$specUrl}",
                dom_id: '#swagger-ui',
                persistAuthorization: true,
                deepLinking: true
            });
        };
    </script>
</body>
</html>
HTML;

        return response($html, 200)->header('Content-Type', 'text/html; charset=UTF-8');
    }
}
