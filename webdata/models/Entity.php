<?php

class EntityRow extends Pix_Table_Row
{
    public function getData()
    {
        $ret = new StdClass;
        $obj = json_decode($this->data->data);
        foreach (json_decode($this->data->keys) as $k) {
            $ret->{$k} = $obj->{$k};
        }
        return $ret;
    }

    public function getBrief($k)
    {
        return json_decode($this->brief)->{$k};
    }

    public function link()
    {
        return sprintf('/index/case/%s/%s/%s/%s',
            urlencode($this->oid),
            urlencode($this->job_number),
            urlencode($this->date),
            urlencode($this->filename)
        );
    }
}

class Entity extends Pix_Table
{
    public function init()
    {
        $this->_name = 'entity';
        $this->_primary = array('date', 'filename');
        $this->_rowClass = 'EntityRow';

        $this->_columns['date'] = array('type' => 'int');
        $this->_columns['filename'] = array('type' => 'varchar', 'size' => 16);
        $this->_columns['oid'] = array('type' => 'varchar', 'size' => 64);
        $this->_columns['brief'] = array('type' => 'jsonb');
        $this->_columns['job_number'] = array('type' => 'varchar', 'size' => 64);
        // 以下由 EntityData::extractStat() 抽出，給 listbyunit / unitstat 篩選與統計用
        $this->_columns['dept_name'] = array('type' => 'text');
        $this->_columns['award_amount'] = array('type' => 'bigint');
        $this->_columns['budget_amount'] = array('type' => 'bigint');
        // 新版採購網公告的 pkPmsMain（2022-05-04 起），有值時原始網址要用它組；舊公告為 NULL，網址可由 date + filename 算出
        $this->_columns['pk_pms_main'] = array('type' => 'text');

        $this->addIndex('oid_jobnumber_date', array('oid', 'job_number', 'date'));
        // /api/tender 查無資料時只用 job_number 找其他機關
        $this->addIndex('jobnumber_oid', array('job_number', 'oid'));

        $this->_relations['data'] = array('rel' => 'has_one', 'type' => 'EntityData');
    }

    public static function getFilename($url)
    {
        if (preg_match('#unPublish\.award\.(.*)#', $url, $matches)) {
            return   'aaa-' . base64_decode($matches[1]);
        } else if (preg_match('#unPublish\.tender\.(.*)#', $url, $matches)) {
            return   'ttd-' . base64_decode($matches[1]);
        } else if (preg_match('#unPublish\.nonAward\.(.*)#', $url, $matches)) {
            return   'anaa-' . base64_decode($matches[1]);
        } elseif (preg_match('#unPublish\.tpRead\.(.*)#', $url, $matches)) {
            return   'idpr-' . base64_decode($matches[1]);
        } elseif (preg_match('#\.xml$#', $url, $matches)) {
            return $url;
        } else {
            throw new Exception("unknown url: $url");
        }
    }

    // 採購網開始有 pkPmsMain 的日期（實際最早 2022-05-04，留一點餘裕）
    const PK_PMS_MAIN_START = 20220501;
    // entity.pk_pms_main 已從 entity_data 補值完成的最早日期；這天以前到 PK_PMS_MAIN_START 之間，API 要回 entity_data 查。
    // 補值全部完成後改成等於 PK_PMS_MAIN_START，API 就完全不讀 entity_data
    const PK_PMS_MAIN_FILLED_FROM = 20230720;

    /**
     * 公告在採購網的原始網址，規則同 EntityData::updateURL()，但不用讀 entity_data：
     * 有 pkPmsMain 用它組，否則由 date + filename 推算（舊資料的 data.url 推算結果與此相同）
     */
    public static function sourceUrl($date, $filename, $pk_pms_main = null)
    {
        if (!is_null($pk_pms_main) and $pk_pms_main !== '') {
            return sprintf("https://web.pcc.gov.tw/tps/QueryTender/query/searchTenderDetail?pkPmsMain=%s", $pk_pms_main);
        }
        try {
            return self::updateUrl('', $date, $filename);
        } catch (Exception $e) {
            return null;
        }
    }

    public static function updateUrl($oldurl, $date = null, $filename = null)
    {
        $url = '';
        if (preg_match('#http://web.pcc.gov.tw/prkms/prms-viewTenderDetailClient.do\?ds=(\d+)&fn=(.*)#', $oldurl, $matches)) {
            $url = sprintf("https://web.pcc.gov.tw/prkms/tender/common/noticeDate/redirectPublic?ds=%s&fn=%s", urlencode($matches[1]), urlencode($matches[2]));
        } elseif (preg_match('#\.xml$#', $filename) and $date) {
            $url = sprintf("https://web.pcc.gov.tw/prkms/tender/common/noticeDate/redirectPublic?ds=%s&fn=%s", urlencode($date), urlencode($filename));
        } elseif (preg_match('#^aaa-(\d*)$#', $filename, $matches)) {
            $url = sprintf("https://web.pcc.gov.tw/prkms/urlSelector/common/atm?pk=" . base64_encode($matches[1]));
        } elseif (preg_match('#^anaa-(\d*)$#', $filename, $matches)) {
            $url = sprintf("https://web.pcc.gov.tw/prkms/urlSelector/common/nonAtm?pk=" . base64_encode($matches[1]));
        } elseif (preg_match('#^idpr-(\d*)$#', $filename, $matches)) {
            $url = sprintf("https://web.pcc.gov.tw/prkms/urlSelector/common/tpRead?pk=" . base64_encode($matches[1]));
        } elseif (preg_match('#^ttd-(\d*)$#', $filename, $matches)) {
            $url = sprintf("https://web.pcc.gov.tw/prkms/urlSelector/common/tpam?pk=" . base64_encode($matches[1]));
        } elseif (preg_match('#^[A-Z]#', $filename) and $date) {
            $url = sprintf("https://web.pcc.gov.tw/prkms/tender/common/noticeDate/redirectPublic?ds=%s&fn=%s", urlencode($date), urlencode($filename . '.xml'));
        } else {
            throw new Exception(sprintf("unknown url: %s, date: %s, filename: %s", $oldurl, $date, $filename));
        }
        return $url;
    }
}
