<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Service;

/**
 * The raw body of a PUT (the bytes of a file), read up to a limit into a temporary stream. PUT and not POST: PHP drops
 * a POST body over post_max_size, often a few MB, while a raw PUT body is only bounded here.
 */
class RequestBody {
	public function __construct(
		private readonly string $source = 'php://input',
	) {
	}

	/**
	 * @return resource a stream at offset 0 holding the whole body
	 * @throws BodyTooLargeException when the body is larger than $maxBytes
	 * @throws \RuntimeException when the body can't be read
	 */
	public function read(int $maxBytes) {
		$in = fopen($this->source, 'rb');
		$out = fopen('php://temp/maxmemory:' . (8 * 1024 * 1024), 'w+b');
		if ($in === false || $out === false) {
			throw new \RuntimeException('the request body could not be read');
		}
		try {
			// one byte more than allowed tells a body at the limit from a larger one
			$copied = stream_copy_to_stream($in, $out, $maxBytes + 1);
		} finally {
			fclose($in);
		}
		if ($copied === false) {
			fclose($out);
			throw new \RuntimeException('the request body could not be read');
		}
		if ($copied > $maxBytes) {
			fclose($out);
			throw new BodyTooLargeException();
		}
		rewind($out);
		return $out;
	}
}
