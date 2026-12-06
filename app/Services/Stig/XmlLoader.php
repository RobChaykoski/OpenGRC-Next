<?php

namespace App\Services\Stig;

use InvalidArgumentException;
use SimpleXMLElement;

/**
 * Load untrusted checklist XML with one security boundary.
 *
 * Both the `.ckl` parser and the XCCDF parser go through here so the guards are
 * audited once: a size cap before libxml sees the string, no document type
 * declaration, no entity substitution and no network access.
 */
final class XmlLoader
{
    public function load(string $xml, string $label = 'checklist', ?int $limit = null): SimpleXMLElement
    {
        $xml = trim($xml);

        if ($xml === '') {
            throw new InvalidArgumentException("The {$label} is empty.");
        }

        $limit ??= (int) config('stig.max_bytes', 25 * 1024 * 1024);

        if (strlen($xml) > $limit) {
            throw new InvalidArgumentException(
                "The {$label} is larger than the configured limit of {$limit} bytes."
            );
        }

        if (stripos($xml, '<!DOCTYPE') !== false) {
            throw new InvalidArgumentException(
                "The {$label} contains a document type declaration. DTDs and external entities are not accepted."
            );
        }

        $previous = libxml_use_internal_errors(true);
        $error = null;

        try {
            // LIBXML_NONET stops network fetches. LIBXML_NOENT is deliberately
            // absent: entity substitution is how an XXE payload becomes data.
            $document = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
            $error = libxml_get_last_error();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($document === false) {
            $reason = is_object($error) ? trim((string) $error->message) : 'unknown error';

            throw new InvalidArgumentException("The {$label} is not well-formed XML: {$reason}");
        }

        return $document;
    }
}
