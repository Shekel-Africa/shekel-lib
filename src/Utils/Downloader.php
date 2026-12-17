<?php

namespace Shekel\ShekelLib\Utils;

use RuntimeException;

abstract class Downloader {
    public $collection, $extension;
    public function __construct(array $collection, $extension)
    {
        $this->collection = $collection;
        $this->extension = $extension;
    }

    abstract public function generateReport($title, $save=false);

    /**
     * Column names, taken from the first row's keys. An empty collection has
     * none (S20-5078): the export is then written without a header row
     * instead of failing on a missing row 0.
     */
    protected function headings(): array
    {
        $first = reset($this->collection);

        return is_array($first) ? array_keys($first) : [];
    }

    public function generateFileName($title) {
        return $title."_".date('d-m-Y').'.'.$this->extension;
    }

    /**
     * Create a private, uniquely named file in the system temp directory to
     * build an export in. Exports must never be written relative to the
     * process working directory: under PHP-FPM that is the service's public/
     * web root, which made every export downloadable by anyone.
     */
    protected function createTempFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'shekel-export-');
        if ($path === false) {
            throw new RuntimeException('Unable to create a temporary file for the export');
        }
        @chmod($path, 0600);

        return $path;
    }
}
