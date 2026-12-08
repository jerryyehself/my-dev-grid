---
slug: cjk-long-text-typography-evidence
title: 繁體中文網頁長文排版：行高、字級、行長與段距的依據整理
import: true
creation_date: 2026-11-13
about_techniques:
  - "CSS"
---
整理網頁上繁體中文長文的五個排版數值（內文行高、內文字級、每行字數、標題字級與行高、標籤最小字級與字距）以及段距，各自在W3C中文排版需求（clreq）、WCAG、中文與拉丁設計系統、閱讀實驗裡找得到什麼依據。

> clreq與WCAG的引文於2026-11-17重新打開原文核對；設計系統的數值與論文摘要依2026-11-13讀取的版本，本次沒有重查。本文的px換算以CSS參考像素、16px＝1em計。

## 速查表 {#s1}

| 數值 | 標準 | 設計系統 | 實驗 |
|---|---|---|---|
| 內文行高 | clreq：行距是字高的50–100%，換算line-height 1.5–2.0；WCAG 1.4.8（AAA）：至少1.5 | 中文UI系統1.5–1.57；Material把中日韓列為需要較大行高的文字 | 條件很粗（單倍對雙倍、行高2.0對3.0）：雙倍比單倍快，3.0比2.0慢 |
| 內文字級 | clreq（印刷）：內文常用五號字，最小六號 | Material 3、TDesign、赫蹏都是16px；Material 2018對中日韓加一級到17px | 14點比10點讀得快；中文要比英文大約1.5倍才有同樣的辨識餘裕 |
| 每行字數 | clreq：書籍多在17–40字，橫排不超過48字；WCAG 1.4.8：中日韓不超過40字 | 赫蹏`max-width:42em` | 校對實驗建議36字 |
| 標題 | clreq（印刷）：每一級大10–20% | TDesign、Material 3：36px／24px；赫蹏h1 32px、h2 24px，行高都是1.5 | 找不到 |
| 標籤最小字級 | clreq（印刷）：內文最小六號 | 中文設計系統最小12–13px；Material 2018中日韓最小說明文字13px | 找不到測中文標籤的實驗 |
| 段距 | clreq：中文書原則上段間不加空；WCAG 1.4.8：段距至少是行距的1.5倍 | 赫蹏：段距等於一整行 | 手機實驗：段間多一整行比較快 |

## 內文行高 {#s2}

| 來源 | 說法 | 換算成CSS line-height |
|---|---|---|
| clreq §7.1.1.5 | 「The line gap for the type area is commonly set to a value between 50% and 100% of the height of the character frame」；「the line gap usually does not exceed the font size. Increasing the line gap beyond the font size does not improve the reading experience.」 | 1.5–2.0，超過2.0沒有好處 |
| WCAG 2.2 SC 1.4.8（AAA） | 「Line spacing (leading) is at least space-and-a-half within paragraphs」 | 一般讀法是至少1.5[^1] |
| WCAG 2.2 SC 1.4.12（AA） | 「Line height (line spacing) to at least 1.5 times the font size」 | 這條是說使用者把行高調到1.5時版面不能壞，不是規定作者要用多少 |
| TDesign | `body-large` 16px／24px | 1.5（後台UI） |
| Ant Design | 「我们建议的主要字体为 14，与之对应的行高为 22」 | 1.57（後台UI） |
| Material 3 | `bodyLarge` 16、height 1.50；中日韓的2021版數值跟英文相同 | 1.5 |
| Material字型分類 | dense類別是「Language scripts that require extra line height to accommodate larger glyphs, including Chinese, Japanese, and Korean.」 | 方向：中文需要比拉丁字更多行高 |
| Apple HIG | 「when you display text in wide columns or long passages, more space between lines (loose leading) can make it easier for people to keep their place」 | 方向：長文用寬鬆行距 |
| 赫蹏（開源中文排版CSS） | `font-size:16px`、`line-height:1.5` | 1.5 |

實驗：

- Huang、Li & Tung 2018（手機，24人，找錯字作業）：行高2.0比3.0讀得快，3.0的美感與舒適評分較高；作者結論是「2-F leading or 1.5-F leading spacing may be the optimal line spacing for Chinese text-reading on a smartphone」，也就是1.5–2.0。
- Chan & Lee 2005（72人，桌機）：雙倍行距比單倍行距讀得快；摘要只寫double／single line spacing，沒有換算成數值。
- 蕭百禾2023（政大心理所碩士論文，眼動）：「行距尺寸增加能使讀者的閱讀處理效率更好」，但「偏大的行距與文字……會使讀者評價下降」，閱讀理解沒有差別；測了哪些行距，摘要與目錄都沒寫。

中文字面比拉丁字滿：Noto Sans TC常用498字的墨高中位數是0.919em，同一字型的x高是0.543em[^2]。行高同為1.5時，中文兩行墨跡之間只剩約0.58em的空白。

## 內文字級 {#s3}

| 來源 | 說法 |
|---|---|
| clreq §7.1.1.5（印刷） | 「Size 5 is usually used for body text」；「The acceptable minimum size for the text in content is Size 6 (7.875 pt ≒ 2.8 mm). If a smaller size is used, it will be difficult to read due to the complex structure of Han characters.」（五號是10.5pt，約3.7mm） |
| Material 3 | `bodyLarge` 16 |
| Material 2018 | 比title小的樣式，dense與tall文字「are one unit larger than they are for englishLike scripts」；dense的`bodyLarge`是17（英文版16） |
| TDesign | `body-large` 16px、`body-medium` 14px |
| Ant Design | 依50公分閱讀距離，主字級「从原先的 12 上升至 14」（後台系統） |
| Apple HIG | 預設字級iOS 17pt、macOS 13pt |
| Chan & Lee 2005 | 14點比10點快，而且「Only character size had a significant influence on comprehension score」 |
| Yen等 2011（眼動） | 「text in 24-pixel characters was read faster than text in 32-pixel characters」 |
| Wang、Lin & Guo 2019（RSVP，30人） | 中文的臨界字級比英文大（24.2對20.7弧分）；中文以字框高度計，英文以x高計 |
| Zhang等 2020（報紙） | 「Chinese characters need to be 1.54 times larger than English letters to provide the same acuity reserve」 |

Noto Sans TC的中文墨高是拉丁x高的1.69倍，大於Zhang 2020要求的1.54倍，所以同樣16px，中文的辨識餘裕不輸拉丁字[^3]。

## 每行字數 {#s4}

| 來源 | 說法 |
|---|---|
| clreq §7.1.1.5 | 「most books have line lengths of body text in the range between 17 to 40 characters」；不少於10字；「For horizontal writing mode, the line length of body copy should not exceed 48 characters.」；行長要是字級的整數倍 |
| WCAG 1.4.8（AAA） | 「Width is no more than 80 characters or glyphs (40 if CJK).」 |
| Chan、Tsang & Ng 2014（校對） | 建議「medium line length (36 characters per line)」 |
| 赫蹏 | `max-width:42em` |
| 蕭百禾2023 | 「三欄位可能因行長較短導致預視效益被浪費」：行太短也不好 |

換算：16px時，一個中文字是16px，40字是640px。用`em`設定寬度，字級改變時欄寬跟著縮放；Tailwind的`max-w-prose`是65ch，`ch`是「0」的寬度，Noto Sans TC的「0」寬0.555em，約36個中文字，但實際字數要看裝置上用的字型。

## 標題字級與行高 {#s5}

| 來源 | 說法 |
|---|---|
| clreq §7.1.3.2（印刷） | 內文9點時，小、中、大標題常用10、12、14點；每一級「should be 10% to 20% larger」 |
| TDesign | `headline-large` 36px／44px、`headline-small` 24px／32px |
| Material 3 | `displaySmall` 36、height 1.22；`headlineSmall` 24、height 1.33 |
| 赫蹏 | h1 32px／48px、h2 24px／36px、h3 20px／36px |
| Ant Design | 「字阶的选择尽量控制在 3-5 种之间，保持克制的原则」 |

網頁設計系統的標題比clreq的印刷範例（約1.1–1.6倍）大得多，36／16＝2.25倍、24／16＝1.5倍；clreq的數字是「For example」，不是規定。標題行高1.22、1.33來自拉丁或UI系統，中文實務參考只有赫蹏的1.5。標題折成兩行時，36px、行高1.22的兩行墨跡之間只剩約0.3em。

## 標籤最小字級與字距 {#s6}

| 來源 | 說法 |
|---|---|
| Apple HIG | 最小字級iOS 11pt、macOS 10pt |
| Material 3 | `labelSmall` 11、`bodySmall` 12；`labelSmall`字距0.5 |
| Material 2018（中日韓） | dense的`bodySmall`是13（英文版12） |
| TDesign | 最小`body-small` 12px／20px |
| Arco | `font-size-body-2` 13px、`body-1` 12px、`caption` 12px |
| clreq §3 | 「Characters in Chinese typesetting are set solid.」（中文密排） |
| Yen等 2011 | 楷體內文「easier to read with 1/8 character spacing than with 1/4 character spacing」（只測了這兩級） |
| 赫蹏 | 內文`letter-spacing:.02em`，h1–h3 `.05em` |
| WCAG 1.4.12 | 字距調到0.12em時版面不能壞 |

依Zhang 2020的1.54倍換算，13px中文的墨高約11.95px，是12px拉丁字x高（約6.5px）的1.84倍，辨識度大約相當於14px的拉丁字[^4]。反過來依clreq的印刷最小內文字（2.8mm），13px比它小約三成，但clreq管的是內文，不是單行標籤。中文標籤加字距沒有找到依據，也沒有反證。

## 段距 {#s7}

| 來源 | 說法 |
|---|---|
| clreq §6.2.1.1 | 原則上中文書段間不加空，但同節也列了「段落不縮排、段間加空」的做法，部分書刊採用 |
| WCAG 1.4.8（AAA） | 「paragraph spacing is at least 1.5 times larger than the line spacing」；說明裡的意思是上一段最後一行頂端到下一段第一行頂端，距離是單倍行距的250% |
| WCAG 1.4.12 | 「Spacing following paragraphs to at least 2 times the font size」（使用者調整時版面不能壞） |
| Huang等 2018（手機） | 段間空白是兩倍行距（多一整行）時，「the reading time of 2-L spacing was significantly less than 1-L spacing」 |
| 赫蹏 | `margin-block-end:24px`，行高24px，段距等於一整行 |

## 研究清單 {#s8}

| 研究 | 樣本與裝置 | 量什麼 |
|---|---|---|
| Chan & Lee 2005，Behaviour & Information Technology 24(2) | 72人，19–24歲，桌機 | 閱讀時間、理解、偏好 |
| Chan & Ng 2012，Ergonomics 55(11) | 摘要沒寫樣本數 | 校對時間與正確率；10點對14點時間沒差，偏好有差 |
| Chan、Tsang & Ng 2014，Human Factors 56(3) | 摘要沒寫樣本數 | 校對；建議「1.5 line spacing」，摘要沒有說明怎麼算 |
| Yen等 2011，Behaviour & Information Technology 30(6) | 眼動，樣本數未見 | 閱讀時間、凝視 |
| Huang、Li & Tung 2018，Applied System Innovation 1(3) | 24名大學生，手機，12pt黑體 | 找錯字時間、主觀評分 |
| Hou等 2020，Ageing & Society 40(2) | 20名57–70歲，iPhone 6 | 行距用「標準行距的倍數」表示，無法換算，只當方向參考 |
| 蕭百禾 2023，政大心理所碩士論文 | 摘要沒寫樣本與水準 | 眼動、理解、主觀評價 |
| Wang、Lin & Guo 2019，Brain and Behavior | 30名大學生，19吋螢幕，宋體 | 臨界字級 |
| Zhang等 2020，Optometry and Vision Science | 報紙量測 | 視力餘裕 |

共同的限制：沒有一篇是在桌機上讀繁體中文長篇文章，多數是校對或找錯字作業，條件之間的間隔很粗（單倍／雙倍、行高2.0／3.0）。

## 結論 {#s9}

- 內文行高1.5–2.0都有標準支持（clreq、WCAG），中文需要比拉丁字更大的行高（Material的dense分類、墨高量測）；1.6和1.75之間沒有任何研究分出差別，選哪個是排版與網格的判斷，不是實驗結果。行高越大文章越長，1.75比1.6長約9%。
- 內文字級16px是設計系統的共同值；17px也站得住（Material 2018對中日韓加一級）。沒有證據顯示16px對中文太小。
- 每行字數上限，clreq（17–40字）與WCAG AAA（≤40字）都落在40字以內，校對實驗的建議值36字也在其中；用`em`設定欄寬，比用`px`或`ch`更容易對準整字數。
- 標題字級沿用網頁設計系統的比例沒有問題；標題行高對中文偏緊的拉丁系統值（1.22、1.33）沒有中文依據，赫蹏的1.5是唯一的中文實務參考。
- 單行標籤用13px有設計系統依據；多行的小字（例如註腳）比較接近clreq說的「內文」，用14px較保守。標籤字距屬於風格選擇。
- 段距的實驗與實務參考都指向「多一整行」，證據來自一篇手機研究與赫蹏，強度弱。

## 來源 {#s10}

- W3C〈Requirements for Chinese Text Layout〉（clreq）：https://www.w3.org/TR/clreq/
- WCAG 2.2 SC 1.4.8：https://www.w3.org/WAI/WCAG22/Understanding/visual-presentation.html
- WCAG 2.2 SC 1.4.12：https://www.w3.org/WAI/WCAG22/Understanding/text-spacing.html
- CSS Values 4（參考像素）：https://www.w3.org/TR/css-values-4/
- Material 3與Material 2018字型數值（Flutter原始碼）：https://github.com/flutter/flutter/blob/master/packages/flutter/lib/src/material/typography.dart
- TDesign字型token：https://github.com/Tencent/tdesign-common/blob/develop/style/web/theme/_font.less
- Ant Design字體：https://ant.design/docs/spec/font
- Arco Design：https://github.com/arco-design/arco-design/blob/main/components/style/theme/global.less
- Apple HIG〈Typography〉：https://developer.apple.com/design/human-interface-guidelines/typography
- 赫蹏（heti）：https://github.com/sivan/heti
- Chan & Lee 2005：https://doi.org/10.1080/0144929042000267073
- Chan & Ng 2012：https://pubmed.ncbi.nlm.nih.gov/22897680/
- Chan、Tsang & Ng 2014：https://pubmed.ncbi.nlm.nih.gov/24930173/
- Yen等 2011：https://ah.lib.nccu.edu.tw/handle/140.119/67706
- Huang、Li & Tung 2018：https://doi.org/10.3390/asi1030024
- Hou等 2020：https://bura.brunel.ac.uk/bitstream/2438/21777/1/FullText.pdf
- 蕭百禾 2023：https://thesis.lib.nccu.edu.tw/thesis/detail/9c8bbc32763bdb021ae4879bf36cb214
- Wang、Lin & Guo 2019：https://pmc.ncbi.nlm.nih.gov/articles/PMC6456801/
- Zhang等 2020：https://pmc.ncbi.nlm.nih.gov/articles/PMC7592886/

[^1]: WCAG說明的「單倍」指「the default spacing for the font」。如果照字型預設行高計算（Noto Sans TC的hhea行高是1.448em），1.5倍會變成約2.17，兩種讀法差很多。1.4.8是AAA，而且只要求「a mechanism is available」。
[^2]: 這兩個值是用字型檔量的，只量了Noto Sans TC 400，沒量明體；墨高取常用498字的中位數，不是整個字集。
[^3]: 依CSS參考像素（「For a nominal arm's length of 28 inches, the visual angle is therefore about 0.0213 degrees」）換算，16px的字身是20.4弧分；clreq的五號字在40公分閱讀距離約32弧分。clreq沒有寫閱讀距離，40公分是借Zhang 2020「臨床近距離大多33或40公分」的推論。
[^4]: 這是推論：換算假設了閱讀距離與參考像素，實際裝置的像素密度各不相同；沒有研究直接測過中文13px標籤。
