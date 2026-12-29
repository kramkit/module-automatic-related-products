<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Console;

use Magento\Framework\Filesystem\Driver\File;

class StandardInput
{
    /**
     * @param File $streams
     */
    public function __construct(private readonly File $streams)
    {
    }

    /**
     * Read one extra byte so the caller can reject oversized input without parsing a truncated object.
     *
     * @param int $limit
     * @return string
     */
    public function read(int $limit): string
    {
        $data = '';
        while (!$this->streams->endOfFile(STDIN) && strlen($data) <= $limit) {
            $chunk = $this->streams->fileRead(STDIN, $limit + 1 - strlen($data));
            if ($chunk === '') {
                break;
            }
            $data .= $chunk;
        }
        return $data;
    }
}
