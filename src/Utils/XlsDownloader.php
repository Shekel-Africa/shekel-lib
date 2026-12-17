<?php

namespace Shekel\ShekelLib\Utils;

class XlsDownloader extends Downloader {

    public function generateReport($title, $save=false)
    {
        $filename = $this->createTempFile();
        $out = fopen($filename, 'w');
        $headings = $this->headings();
        if ($headings !== []) {
            fputcsv($out, $headings);
        }
        foreach($this->collection as $line)
        {
            fputcsv($out, $line, "\t");
        }
        fclose($out);
        $newFileName = $this->generateFileName($title);
        $headers = [
            'Cache-Control'       => 'must-revalidate, post-check=0, pre-check=0',   
            'Content-type'        => 'application/vnd.ms-excel',
            'Content-Disposition' => "attachment; filename=$newFileName",
            'Expires'             => '0',
            'Pragma'              => 'no-cache',
        ];
        return response()->download($filename, $newFileName, $headers)->deleteFileAfterSend(true);
    }
}
