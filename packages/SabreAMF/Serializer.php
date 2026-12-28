<?php

    /**
     * SabreAMF_Serializer
     *
     * @package SabreAMF
     * @version $Id: Serializer.php 233 2009-06-27 23:10:34Z evertpot $
     * @copyright Copyright (C) 2006-2009 Rooftop Solutions. All rights reserved.
     * @author Evert Pot (http://www.rooftopsolutions.nl/)
     * @licence http://www.freebsd.org/copyright/license.html  BSD License (4 Clause)
 *
 * Modified for MediaServer TypePHP AOT compatibility (2026-12):
 *   - removed top-level require_once statements
 *   - added type declarations / AOT-compatible reference semantics
     */


    /**
     * Abstract Serializer
     *
     * This is the abstract serializer class. This is used by the AMF0 and AMF3 serializers as a base class
     */
    abstract class SabreAMF_Serializer {

        /**
         * stream
         *
         * @var SabreAMF_OutputStream
         */
        protected SabreAMF_OutputStream $stream;

        /**
         * __construct
         *
         * @param SabreAMF_OutputStream $stream
         * @return void
         */
        public function __construct(SabreAMF_OutputStream $stream) {

            $this->stream = $stream;

        }

        /**
         * writeAMFData
         *
         * @param mixed $data
         * @param int $forcetype
         * @return mixed
         */
        public abstract function writeAMFData($data,$forcetype=null);

        /**
         * getStream
         *
         * @return SabreAMF_OutputStream
         */
        public function getStream() {

            return $this->stream;

        }

        /**
         * getRemoteClassName
         *
         * @param string $localClass
         * @return mixed
         */
        protected function getRemoteClassName(string $localClass) {

            return SabreAMF_ClassMapper::getRemoteClass($localClass);

        }

    }


