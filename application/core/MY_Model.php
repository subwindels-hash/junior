<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class MY_Model extends CI_Model {
    protected $table;
    protected $primary_key = 'id';
    protected $legacy_brand_fields = array();

    public function find_by_id($id){
        return $this->normalize_legacy_brand_row($this->db->where($this->primary_key,$id)->get($this->table)->row());
    }
    public function find_by_public_id($pid){
        return $this->normalize_legacy_brand_row($this->db->where('public_id',$pid)->get($this->table)->row());
    }
    public function find_by($where){
        return $this->normalize_legacy_brand_rows($this->db->where($where)->get($this->table)->result());
    }

    protected function normalize_legacy_brand_text($value){
        $legacy = 'Active'.' Digital'.' Hub';
        if (!is_string($value) || $value === '' || stripos($value, $legacy) === false) {
            return $value;
        }
        return preg_replace('/'.preg_quote($legacy, '/').'/i', 'Windels Social Panel', $value);
    }

    protected function normalize_legacy_brand_row($row, ?array $fields = null){
        if (!is_object($row)) return $row;
        $cols = $fields !== null ? $fields : $this->legacy_brand_fields;
        foreach ($cols as $col) {
            if (isset($row->$col) && is_string($row->$col)) {
                $row->$col = $this->normalize_legacy_brand_text($row->$col);
            }
        }
        return $row;
    }

    protected function normalize_legacy_brand_rows($rows, ?array $fields = null){
        if (!is_array($rows)) return $rows;
        foreach ($rows as $row) {
            $this->normalize_legacy_brand_row($row, $fields);
        }
        return $rows;
    }

    protected function new_public_id(){
        // Public IDs must fit CHAR(26), with or without Composer installed.
        if (class_exists(\Ulid\Ulid::class)) return (string)\Ulid\Ulid::generate();
        return bin2hex(random_bytes(13));
    }

    protected function now_utc(){ return gmdate('Y-m-d H:i:s'); }
}
