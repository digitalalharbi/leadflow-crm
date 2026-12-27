<?php

namespace App\Domain\Agents;

use RuntimeException;

/** Something that must stay inside the product was about to be handed to an outside language model. */
final class ModelPayloadRefused extends RuntimeException {}
