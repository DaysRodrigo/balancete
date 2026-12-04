<?php

namespace App\Mcp;

use App\Support\RowCap;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Throwable;

/**
 * One app tool (App\Tools) as an MCP tool: same name, description and JSON schema,
 * the result as JSON text. The app tool validates the arguments; its structured
 * error goes back as a tool error, so the client can fix the call.
 */
#[IsReadOnly]
#[IsIdempotent]
#[IsDestructive(false)]
class ToolAdapter extends Tool
{
    public const FAILED = 'The tool failed to run.';

    /** @param  object  $appTool  one of App\Tools: name(), description(), parameters() and handle(array) */
    public function __construct(private object $appTool) {}

    public function name(): string
    {
        return $this->appTool->name();
    }

    public function title(): string
    {
        return Str::headline($this->name());
    }

    public function description(): string
    {
        return $this->appTool->description();
    }

    public function handle(Request $request): Response
    {
        try {
            $result = RowCap::result($this->appTool->handle(RowCap::arguments($request->all())));
        } catch (Throwable $e) {
            // Never the message: it can carry SQL or data.
            Log::warning('MCP tool failed.', ['tool' => $this->name(), 'exception' => class_basename($e)]);

            return Response::error($this->json(['error' => self::FAILED]));
        }

        return isset($result['error']) ? Response::error($this->json($result)) : Response::text($this->json($result));
    }

    /** The app tool's own schema, not the package's schema builder: one source for chat and MCP. */
    public function toArray(): array
    {
        return [...parent::toArray(), 'inputSchema' => RowCap::schema($this->appTool->parameters())];
    }

    private function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
