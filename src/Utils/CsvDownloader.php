<?php

namespace Shekel\ShekelLib\Utils;

use Shekel\ShekelLib\Utils\Downloader;

class CsvDownloader extends Downloader { 

    public function generateReport($title, $save = false) {
        $filename = $this->createTempFile();
        $out = fopen($filename, 'w');
        $headings = $this->headings();
        if ($headings !== []) {
            fputcsv($out, $headings);
        }
        foreach($this->collection as $line)
        {
            fputcsv($out, $line);
        }
        fclose($out);
        $newFileName = $this->generateFileName($title);
        $headers = [
            'Cache-Control'       => 'must-revalidate, post-check=0, pre-check=0',   
            'Content-type'        => 'text/csv',
            'Content-Disposition' => "attachment; filename=$newFileName",
            'Expires'             => '0',
            'Pragma'              => 'public',
        ];
        return response()->download($filename, $newFileName, $headers)->deleteFileAfterSend(true);
    }
}
