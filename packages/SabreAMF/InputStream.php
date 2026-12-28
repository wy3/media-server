<?php

/**
 * SabreAMF_InputStream
 *
 * This is the InputStream class. You construct it with binary data and it can read doubles, longs, ints, bytes, etc. while maintaining the cursor position
 *
 * @package SabreAMF
 * @version $Id: InputStream.php 233 2009-06-27 23:10:34Z evertpot $
 * @copyright Copyright (C) 2006-2009 Rooftop Solutions. All rights reserved.
 * @author Evert Pot (http://www.rooftopsolutions.nl)
 * @licence http://www.freebsd.org/copyright/license.html  BSD License (4 Clause)
 *
 * Modified for MediaServer TypePHP AOT compatibility (2026-12):
 *   - removed top-level require_once statements
 *   - added type declarations / AOT-compatible reference semantics
 */
class SabreAMF_InputStream
{

    /**
     * cursor
     *
     * @var int
     */
    private int $cursor = 0;
    /**
     * rawData
     *
     * @var string
     */
    private string $rawData = '';


    /**
     * __construct
     *
     * @param string $data
     * @return void
     */
    public function __construct(string $data)
    {

        //Rawdata has to be a string
        
        $this->rawData = $data;

    }

    /**
     * &readBuffer
     *
     * @param int $length
     * @return mixed
     */
    public function readBuffer(int $length): string
    {

        if ($length + $this->cursor > strlen($this->rawData)) {
            throw new Exception('Buffer underrun at position: ' . $this->cursor . '. Trying to fetch ' . $length . ' bytes');
        }
        $data = substr($this->rawData, $this->cursor, $length);
        $this->cursor += $length;
        return $data;

    }

    /**
     * readByte
     *
     * @return int
     */
    public function readByte(): int
    {

        return ord($this->readBuffer(1));

    }

    /**
     * readInt
     *
     * @return int
     */
    public function readInt(): int
    {

        $block = $this->readBuffer(2);
        $int = unpack("n", $block);
        return (int)$int[1];

    }


    /**
     * readDouble
     *
     * @return float
     */
    public function readDouble(): float
    {
        $double = $this->readBuffer(8);
        $result = unpack('E', $double);
        return (float)$result[1];
    }

    /**
     * readLong
     *
     * @return int
     */
    public function readLong(): int
    {

        $block = $this->readBuffer(4);
        $long = unpack("N", $block);
        return (int)$long[1];
    }

    /**
     * readInt24
     *
     * return int
     */
    public function readInt24(): int
    {

        $block = chr(0) . $this->readBuffer(3);
        $long = unpack("N", $block);
        return (int)$long[1];

    }

    public function isEnd(): bool
    {
        return !isset($this->rawData[$this->cursor + 1]);
    }

}



