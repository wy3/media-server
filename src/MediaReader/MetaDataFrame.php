<?php

declare(strict_types=1);

namespace MediaServer\MediaReader;


use MediaServer\Utils\BinaryInputStream;

class MetaDataFrame extends BinaryInputStream implements MediaFrame
{
    public int $FRAME_TYPE = MediaFrame::META_FRAME;

    public function __construct(string $data = "")
    {
        parent::__construct($data);
    }

    public function __toString(): string
    {
        return $this->dump();
    }

}