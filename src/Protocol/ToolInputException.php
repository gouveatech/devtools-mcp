<?php

declare(strict_types=1);

namespace GouveaTech\DevToolsMcp\Protocol;

use InvalidArgumentException;

/** Erro de validação dos parâmetros enviados para uma ferramenta MCP (-32602). */
final class ToolInputException extends InvalidArgumentException
{
}
