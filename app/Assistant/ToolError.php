<?php

namespace App\Assistant;

use RuntimeException;

/** Erreur renvoyée à l'assistant comme résultat d'outil en erreur (il peut la corriger ou l'expliquer). */
final class ToolError extends RuntimeException {}
