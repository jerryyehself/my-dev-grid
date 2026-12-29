<?php

namespace Tests\Feature;

/**
 * 站上的文章還存成文件時，匯入的結果跟存成作品時一樣：同一組測試換一種存法再跑一次。
 */
class ArticleSourceImportOfDocumentsTest extends ArticleSourceImportTest
{
    protected bool $storesDocuments = true;
}
