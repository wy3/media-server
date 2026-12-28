<?php






    /**
     * SabreAMF_AMF0_Deserializer
     *
     * @package SabreAMF
     * @subpackage AMF0
     * @version $Id: Deserializer.php 233 2009-06-27 23:10:34Z evertpot $
     * @copyright Copyright (C) 2006-2009 Rooftop Solutions. All rights reserved.
     * @author Evert Pot (http://www.rooftopsolutions.nl/)
     * @licence http://www.freebsd.org/copyright/license.html  BSD License (4 Clause)
 *
 * Modified for MediaServer TypePHP AOT compatibility (2026-12):
 *   - removed top-level require_once statements
 *   - added type declarations / AOT-compatible reference semantics
     * @uses SabreAMF_Const
     * @uses SabreAMF_AMF0_Const
     * @uses SabreAMF_AMF3_Deserializer
     * @uses SabreAMF_AMF3_Wrapper
     * @uses SabreAMF_TypedObject
     */
    class SabreAMF_AMF0_Deserializer extends SabreAMF_Deserializer {

        /**
         * refList
         *
         * @var array
         */
        private array $refList = array();

        /**
         * amf3Deserializer
         *
         * @var SabreAMF_AMF3_Deserializer
         */
        private ?SabreAMF_AMF3_Deserializer $amf3Deserializer = null;

        /**
         * readAMFData
         *
         * @param int $settype
         * @param bool $newscope
         * @return mixed
         */
        public function readAMFData($settype = null, bool $newscope = false) {

           if ($newscope) $this->refList = array();

           if (is_null($settype)) {
                $settype = $this->stream->readByte();
           }

           switch ($settype) {

                case SabreAMF_AMF0_Const::DT_NUMBER      : return $this->stream->readDouble();
                case SabreAMF_AMF0_Const::DT_BOOL        : return $this->stream->readByte()==true;
                case SabreAMF_AMF0_Const::DT_STRING      : return $this->readString();
                case SabreAMF_AMF0_Const::DT_OBJECT      : return $this->readObject();
                case SabreAMF_AMF0_Const::DT_NULL        : return null;
                case SabreAMF_AMF0_Const::DT_UNDEFINED   : return null;
                case SabreAMF_AMF0_Const::DT_REFERENCE   : return $this->readReference();
                case SabreAMF_AMF0_Const::DT_MIXEDARRAY  : return $this->readMixedArray();
                case SabreAMF_AMF0_Const::DT_ARRAY       : return $this->readArray();
                case SabreAMF_AMF0_Const::DT_DATE        : return $this->readDate();
                case SabreAMF_AMF0_Const::DT_LONGSTRING  : return $this->readLongString();
                case SabreAMF_AMF0_Const::DT_UNSUPPORTED : return null;
                case SabreAMF_AMF0_Const::DT_XML         : return $this->readLongString();
                case SabreAMF_AMF0_Const::DT_TYPEDOBJECT : return $this->readTypedObject();
                case SabreAMF_AMF0_Const::DT_AMF3        : return $this->readAMF3Data();
                default                   :  throw new Exception('Unsupported type: 0x' . strtoupper(str_pad(dechex($settype),2,0,STR_PAD_LEFT))); return false;

           }

        }

        /**
         * readObject
         *
         * @return object
         */
        public function readObject(): array {

            $object = array();
            $refIndex = count($this->refList);
            $this->refList[$refIndex] = $object;
            while (true) {
                $key = $this->readString();
                $vartype = $this->stream->readByte();
                if ($vartype==SabreAMF_AMF0_Const::DT_OBJECTTERM) break;
                $object[$key] = $this->readAmfData($vartype);
            }
            if (defined('SABREAMF_OBJECT_AS_ARRAY')) {
                $object = (object)$object;
            }
            return $object;

        }

        /**
         * readReference
         *
         * @return object
         */
        public function readReference() {

            $refId = $this->stream->readInt();
            if (isset($this->refList[$refId])) {
                return $this->refList[$refId];
            } else {
                throw new Exception('Invalid reference offset: ' . $refId);
            }

        }


        /**
         * readArray
         *
         * @return array
         */
        public function readArray(): array {

            $length = $this->stream->readLong();
            $arr = array();
            $refIndex = count($this->refList);
            $this->refList[$refIndex] = $arr;
            while($length--) $arr[] = $this->readAMFData();
            return $arr;

        }

        /**
         * readMixedArray
         *
         * @return array
         */
        public function readMixedArray(): array {

            $highestIndex = $this->stream->readLong();
            return $this->readObject();

        }

       /**
         * readString
         *
         * @return string
         */
        public function readString(): string {

            $strLen = $this->stream->readInt();
            return $this->stream->readBuffer($strLen);

        }

        /**
         * readLongString
         *
         * @return string
         */
        public function readLongString(): string {

            $strLen = $this->stream->readLong();
            return $this->stream->readBuffer($strLen);

        }

        /**
         *
         * readDate
         *
         * @return int
         */
        public function readDate(): DateTime {

            // Unix timestamp in seconds. We strip the millisecond part
            $timestamp = floor($this->stream->readDouble() / 1000);

            // we are ignoring the timezone
            $timezoneOffset = $this->stream->readInt();
            //if ($timezoneOffset > 720) $timezoneOffset = ((65536 - $timezoneOffset));
            //$timezoneOffset=($timezoneOffset * 60) - date('Z');

            $dateTime = new DateTime('@' . $timestamp);

            return $dateTime;

        }

        /**
         * readTypedObject
         *
         * @return object
         */
        public function readTypedObject() {

            $classname = $this->readString();

            $isMapped = false;

            if ($classname = $this->getLocalClassName($classname)) {
                $rObject = new $classname();
                $isMapped = true;
            } else {
                $rObject = new SabreAMF_TypedObject($classname,null);
            }
            $this->refList[] = $rObject;

            $props = array();
            while (true) {
                $key = $this->readString();
                $vartype = $this->stream->readByte();
                if ($vartype==SabreAMF_AMF0_Const::DT_OBJECTTERM) break;
                $props[$key] = $this->readAmfData($vartype);
            }

            if ($isMapped) {
                foreach($props as $k=>$v)
                    $rObject->$k = $v;
            } else {
                $rObject->setAMFData($props);
            }

            return $rObject;

        }

        /**
         * readAMF3Data
         *
         * @return SabreAMF_AMF3_Wrapper
         */
        public function readAMF3Data() {

            $amf3Deserializer = new SabreAMF_AMF3_Deserializer($this->stream);
            return new SabreAMF_AMF3_Wrapper($amf3Deserializer->readAMFData());

        }


   }


