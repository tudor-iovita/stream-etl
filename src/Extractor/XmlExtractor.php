<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Extractor;

use Generator;
use SimpleXMLElement;
use Throwable;
use Vendor\StreamEtl\Contract\ExtractorInterface;
use Vendor\StreamEtl\Exception\ExtractionException;
use Vendor\StreamEtl\Exception\MalformedRecordException;
use XMLReader;

final class XmlExtractor implements ExtractorInterface
{
    private string $filePath;

    private string $recordNode;

    public function __construct(string $filePath, string $recordNode)
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new ExtractionException(sprintf('XML file does not exist or is not readable: "%s".', $filePath));
        }

        if (trim($recordNode) === '') {
            throw new ExtractionException('Target XML record node name cannot be empty.');
        }

        $this->filePath = $filePath;
        $this->recordNode = $recordNode;
    }

    /**
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    public function extract(): Generator
    {
        $reader = new XMLReader();
        $previousLibXmlErrorState = libxml_use_internal_errors(true);
        libxml_clear_errors();

        if (!$reader->open($this->filePath, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)) {
            libxml_use_internal_errors($previousLibXmlErrorState);
            throw new ExtractionException(sprintf('Unable to open XML stream "%s".', $this->filePath));
        }

        $recordIndex = 0;

        try {
            while ($reader->read()) {
                $this->assertNoLibXmlErrors($recordIndex + 1);

                if ($reader->nodeType === XMLReader::ELEMENT && $reader->name === $this->recordNode) {
                    $recordIndex++;
                    $outerXml = $reader->readOuterXml();
                    $this->assertNoLibXmlErrors($recordIndex);

                    if ($outerXml === '' || $outerXml === false) {
                        throw new MalformedRecordException(
                            sprintf('Failed to read XML node <%s> at record #%d.', $this->recordNode, $recordIndex),
                            null,
                            $recordIndex
                        );
                    }

                    yield $recordIndex => $this->parseNodeSubtree($outerXml, $recordIndex);

                    if (!$reader->next($this->recordNode)) {
                        $this->assertNoLibXmlErrors($recordIndex + 1);
                        break;
                    }
                }
            }

            $this->assertNoLibXmlErrors($recordIndex + 1);
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previousLibXmlErrorState);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function parseNodeSubtree(string $outerXml, int $recordIndex): array
    {
        try {
            $element = new SimpleXMLElement($outerXml, LIBXML_NONET | LIBXML_NOCDATA);
            $encoded = json_encode($element, JSON_THROW_ON_ERROR);
            /** @var mixed $decoded */
            $decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);

            if (!is_array($decoded)) {
                return ['value' => $decoded];
            }

            return $decoded;
        } catch (Throwable $e) {
            throw new MalformedRecordException(
                sprintf('Malformed XML subtree in <%s> at record #%d: %s', $this->recordNode, $recordIndex, $e->getMessage()),
                $outerXml,
                $recordIndex,
                0,
                $e
            );
        }
    }

    private function assertNoLibXmlErrors(int $recordIndex): void
    {
        $error = libxml_get_last_error();
        if ($error !== false) {
            libxml_clear_errors();
            throw new MalformedRecordException(
                sprintf('XML parse error near record #%d (line %d): %s', $recordIndex, $error->line, trim($error->message)),
                null,
                $recordIndex
            );
        }
    }
}
