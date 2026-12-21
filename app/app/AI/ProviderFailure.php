<?php

namespace App\AI;

use RuntimeException;

// Messages must never include remote bodies, prompts, credentials or URLs.
final class ProviderFailure extends RuntimeException {}
