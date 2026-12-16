<?php

declare(strict_types=1);

namespace BertaWeb;

/**
 * BERTA failed or answered something unexpected. The message is BERTA's last E> line when there is one.
 */
final class BertaError extends \RuntimeException
{
}
