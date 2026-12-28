<?php

    /**
     * SabreAMF_Deserializer
     *
     * @package SabreAMF
     * @version $Id: Deserializer.php 233 2009-06-27 23:10:34Z evertpot $
     * @copyright Copyright (C) 2006-2009 Rooftop Solutions. All rights reserved.
     * @author Evert Pot (http://www.rooftopsolutions.nl/)
     * @licence http://www.freebsd.org/copyright/license.html  BSD License (4 Clause)
 *
 * Modified for MediaServer TypePHP AOT compatibility (2026-12):
 *   - removed top-level require_once statements
 *   - added type declarations / AOT-compatible reference semantics
     */


    /**
     * SabreAMF_Deserializer
     *
     * This is the abstract Deserializer. The AMF0 and AMF3 classes descent from this class
     */
    abstract class SabreAMF_Deserializer {

        /**
         * stream
         *
         * @var SabreAMF_InputStream
         */
        protected SabreAMF_InputStream $stream;

        /**
         * __construct
         *
         * @param SabreAMF_InputStream $stream
         * @return void
         */
        public function __construct(SabreAMF_InputStream $stream) {

            $this->stream = $stream;

        }

        /**
         * readAMFData
         *
         * Starts reading an AMF block from the stream
         *
         * @param mixed $settype
         * @return mixed
         */
        public abstract function readAMFData($settype = null);


        /**
         * getLocalClassName
         *
         * @param string $remoteClass
         * @return mixed
         */
        protected function getLocalClassName(string $remoteClass) {

            return SabreAMF_ClassMapper::getLocalClass($remoteClass);

        }

   }


