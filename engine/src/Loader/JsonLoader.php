<?php

declare(strict_types=1);

namespace YourPWR\Loader;

use JsonException;
use RuntimeException;

if (!defined('ABSPATH')) {
    exit;
}

class JsonLoader
{
    /**
     * Load and decode a JSON file.
     *
     * @param string $filename
     * @return array
     * @throws RuntimeException
     */
    public function load(string $filename): array
    {
        if (!file_exists($filename)) {
            throw new RuntimeException(
                esc_html("JSON file not found: {$filename}")
            );
        }

        if (!is_readable($filename)) {
            throw new RuntimeException(
                esc_html("JSON file is not readable: {$filename}")
            );
        }

        $json = file_get_contents($filename);

        if ($json === false) {
            throw new RuntimeException(
                esc_html("Unable to read JSON file: {$filename}")
            );
        }

	try {
	    $data = json_decode(
	       	$json,
        	true,
	        512,
        	JSON_THROW_ON_ERROR
	    );
	} catch (JsonException $e) {
	    throw new RuntimeException(
	        esc_html("Invalid JSON in '" . basename($filename) . "': " . $e->getMessage())
	    );
	}

        if (!is_array($data)) {
            throw new RuntimeException(
                esc_html("JSON root element must be an object or array: {$filename}")
            );
        }

        return $data;
    }
}