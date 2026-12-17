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
     * Whether there is any row to export. An empty collection has no row 0 to
     * take column names from (S20-5078): the export is then written without a
     * header row instead of failing with "Undefined array key 0".
     */
    protected function hasRows(): bool
    {
        return $this->collection !== [];
    }

    /**
     * Column names, from row 0's keys as before, or from the first row when
     * the collection is not keyed from 0. None for an empty collection.
     */
    protected function headings(): array
    {
        if (! $this->hasRows()) {
            return [];
        }

        $first = array_key_exists(0, $this->collection) ? $this->collection[0] : reset($this->collection);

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
