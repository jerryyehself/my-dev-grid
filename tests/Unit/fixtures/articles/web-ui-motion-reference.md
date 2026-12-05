---
slug: web-ui-motion-reference
title: 網頁介面動態設計：時長、曲線與適用範圍整理
import: true
creation_date: 2026-10-04
about_techniques:
  - "CSS"
  - "Vue"
---
整理網頁介面動態（UI motion）的常見規範：Apple、NN/g與設計工程師對動畫目的與時長的說法，五個設計系統的時長與緩動曲線，瀏覽器對換頁轉場、捲動驅動動畫的支援，效能規則，以及業界把動畫放在哪些頁面。

> 引述依各官方頁面整理，NN/g、Emil Kowalski、IBM Carbon、Atlassian、Fluent 2、Polaris、WCAG、ThoughtWorks Radar、CSS-Tricks的原文於2026-11-17重新核對；瀏覽器支援依MDN browser-compat-data 8.1.9（2026-11-12）；函式庫大小取自bundlephobia（2026-11-17）。

## 動畫時長 {#s1}

| 來源 | 說法 |
|---|---|
| NN/g | 「the duration of most animations should be in the range of 100–500 ms」；「At 500ms, animations start to feel like a real drag for users」；「In most cases, a range of 100–400 ms is appropriate」 |
| NN/g | 進場比退場長：彈出視窗「may take 300ms to appear, but only 200 or 250ms to disappear」 |
| NN/g | 「the more frequent the animation, the more subtle and shorter you'll want it to be」 |
| Emil Kowalski（設計工程師） | 「Your animations should also usually be shorter than 300ms」 |
| Emil Kowalski | 「never animate keyboard initiated actions. These actions are repeated sometimes hundreds of times a day」 |

## 動畫的目的 {#s2}

- Apple HIG〈Motion〉：「Don't add motion for the sake of adding motion. Gratuitous or excessive animation can distract people」，並要尊重系統的「減少動態」設定。
- Apple WWDC 2018〈Designing Fluid Interfaces〉：流動感來自可以打斷、立即回應，用彈簧物理描述動作（阻尼與反應速度兩個參數，不是固定曲線）[^1]。
- Emil Kowalski：到處加動畫，使用者會疲乏，動畫也失去作用。
- UX in Motion（Issara Willenskomer）列了12個原則：緩動、錯開與延遲、父子連動、變形、數值變化、遮罩、疊層、複製、遮蔽、視差、立體感、推拉鏡頭。網頁最常用的是前三個：所有動作都有加減速、一組元素依序出現表達層級、一個元素動時相關元素跟著動表達關係。

## 設計系統的動態token {#s3}

| 設計系統 | 時長 | 主要曲線 | 備註 |
|---|---|---|---|
| Material 3 | 短50–200、中250–400、長450–600ms | 標準`cubic-bezier(0.2, 0, 0, 1)`；進場減速`(0.05, 0.7, 0.1, 1)`；退場加速`(0.3, 0, 0.8, 0.15)` | 另定義四種轉場：container transform、shared axis、fade through、fade |
| IBM Carbon | 70、110、150、240、400、700ms | productive `(0.2, 0, 0.38, 0.9)`；expressive `(0.4, 0.14, 0.3, 1)` | productive給高頻、講效率的操作；expressive「for occasional, important moments」 |
| Atlassian | 互動50–150ms；轉場150–400ms | 進場`(0, 0.4, 0, 1)` | 下拉選單150ms、對話框250ms；元素越大時間越長 |
| Microsoft Fluent 2 | 50、100、150、200、250、300、400、500ms | 九條曲線，例如easy-ease `(0.33, 0, 0.67, 1)`、減速`(0.1, 0.9, 0.2, 1)`、加速`(0.9, 0.1, 1, 0.2)` | 「Give larger elements more time to animate than smaller elements」 |
| Shopify Polaris | 0–500ms每50ms一級，另有5000ms | `ease` `(0.25, 0.1, 0.25, 1)`：「A great default for any user interaction」；ease-out `(0.19, 0.91, 0.38, 1)` | |


## 元件的常見做法 {#s4}

| 元件 | 常見做法 | 依據 |
|---|---|---|
| hover（按鈕、卡片） | 變色或極小位移，100–150ms | NN/g：簡單回饋約100ms；Atlassian互動50–150ms |
| 下拉、彈出框、tooltip | 淡入加微縮放，進場約150–250ms，退場更短 | Atlassian下拉150ms；NN/g進長退短 |
| 對話框、側欄 | 進場約250–300ms，退場200–250ms | Atlassian對話框250ms；NN/g 300／200–250 |
| 換頁 | 淡入淡出，約200–300ms | Material fade through |
| 分頁、幾選一切換 | 選中的指示條滑過去 | Material shared axis |
| 清單重排、篩選 | 項目平滑移位 | Vue `<TransitionGroup>`、AutoAnimate |
| 鍵盤快捷鍵、高頻操作 | 不加 | Emil Kowalski |
| 視差、捲動劫持 | 不做 | NN/g、bruta11y（見下節） |

## 限制與反對意見 {#s5}

- NN/g〈Parallax〉：目標導向的使用者捲得快，「may miss important content presented using parallax」；視差也會讓人暈眩，iOS因此加了「減少動態」設定。
- 捲動劫持（scrolljacking）實測引來「annoyed reactions」，搭配視差時對前庭障礙者「basically unusable」（bruta11y）。
- WCAG 2.3.3（AAA）：「Motion animation triggered by interaction can be disabled, unless the animation is essential to the functionality or the information being conveyed.」
- 「28%使用者有動暈」「40%前庭障礙者常有捲動問題」這類數字來自部落格轉述，找不到原始研究[^2]。

## 瀏覽器支援 {#s6}

| 功能 | Chrome | Safari | Firefox | 用途 |
|---|---|---|---|---|
| 同頁View Transitions（`document.startViewTransition`） | 111 | 18 | 144 | SPA換頁轉場 |
| 跨頁View Transitions（`@view-transition`） | 126 | 18.2 | 只有預覽版 | 多頁式網站 |
| CSS捲動驅動動畫（`animation-timeline: scroll()`／`view()`） | 115 | 26 | 159 | 跟著捲動播放，不用JS |
| CSS `linear()`緩動（可模擬彈簧） | 113 | 17.2 | 112 | 彈簧手感 |
| `prefers-reduced-motion` | 74 | 10.1 | 63 | 減少動態 |

Firefox 159在2026-10-27發布[^3]；要支援更舊的Firefox，捲動驅動動畫可以用`@supports`包起來，不支援時退回靜態或改用IntersectionObserver觸發。

## 效能 {#s7}

- 只對`transform`和`opacity`做動畫：它們在合成層處理，不觸發重新排版；動`width`、`height`、`margin`、`top`會佔用主執行緒，拖慢互動回應（INP）（web.dev〈animations guide〉）。
- 實例：idealo的技術部落格記錄一個`mask-image`動畫讓INP退步約5%，改成transform／opacity後恢復。
- 首屏動畫會拖慢LCP；畫面外的動畫等捲到再初始化（web.dev〈Web Vitals〉）。

## 函式庫 {#s8}

| 工具 | 適合 | 大小／授權 |
|---|---|---|
| CSS transition／keyframes，加上Vue `<Transition>` | 開合、淡入淡出、hover | 零依賴 |
| View Transitions API | 換頁 | 瀏覽器原生 |
| AutoAnimate（`@formkit/auto-animate`） | 清單新增、刪除、重排自動補動畫 | 約3.5KB gzip[^4] |
| `@vueuse/motion` | 宣告式彈簧動畫 | 約14KB gzip |
| Motion for Vue（`motion-v`） | 彈簧、版面動畫、捲動動畫 | 整包約83KB gzip，依引入的功能而定 |
| GSAP＋ScrollTrigger | 複雜時間軸、捲動敘事 | Webflow收購後宣布「GSAP 100% free」 |
| Lenis（平滑捲動） | 改變捲動手感 | ThoughtWorks Technology Radar（2024-10，Assess）：可能有無障礙問題，「could confuse users with disabilities」 |

## 業界把動畫放在哪裡 {#s9}

- **Apple**：捲動敘事（依捲動進度把上千張圖畫到canvas上）只出現在AirPods、iPhone、Vision Pro這類產品行銷頁。CSS-Tricks的仿作教學估算，同一頁放好幾個這種效果時，會有1,609個請求、傳輸55.8MB。支援、結帳、開發者文件相對靜態。
- **Stripe**：行銷頁動畫豐富，文件與Dashboard以清楚和效率為主；這是第三方的分析，不是Stripe的官方說法。

## 結論 {#s10}

- 各來源一致的範圍：大部分動畫100–400ms，超過500ms就讓人覺得拖；越常用的操作越短，鍵盤操作不加；進場用減速曲線，退場用加速曲線而且更短。依據：NN/g、Emil Kowalski，以及Material、Carbon、Atlassian的token。
- 流動感的主要來源是全站統一的節奏（同一組時長與曲線、可以打斷），不是捲動特效。依據：Apple HIG與WWDC 2018；Apple自己也只在產品行銷頁用捲動敘事。
- 動畫強度可以依頁面性質分級：行銷、品牌敘事這類「探索型」頁面可以豐富，閱讀、工具、後台這類「做事型」頁面安靜。依據：Carbon的productive／expressive分法，以及Apple的頁面分布。
- 視差、捲動劫持、改變原生捲動手感的平滑捲動有明確的反對意見，涉及前庭障礙與動暈。依據：NN/g、bruta11y、WCAG 2.3.3。
- 換頁轉場三大瀏覽器都能用；捲動驅動動畫到2026-10的Firefox 159才進正式版，要照顧舊版就用`@supports`漸進增強。

## 來源 {#s11}

- NN/g〈Executing UX Animations: Duration and Motion Characteristics〉：https://www.nngroup.com/articles/animation-duration/
- NN/g〈Parallax Scrolling〉：https://www.nngroup.com/articles/parallax-usability/
- Emil Kowalski〈Great animations〉：https://emilkowal.ski/ui/great-animations
- Apple HIG〈Motion〉：https://developer.apple.com/design/human-interface-guidelines/motion
- WWDC 2018〈Designing Fluid Interfaces〉：https://developer.apple.com/videos/play/wwdc2018/803/
- UX in Motion Manifesto：https://medium.com/ux-in-motion/creating-usability-with-motion-the-ux-in-motion-manifesto-a87a4584ddc
- Material 3 motion tokens：https://m3.material.io/styles/motion/easing-and-duration/tokens-specs
- IBM Carbon motion：https://carbondesignsystem.com/elements/motion/overview/
- Atlassian motion：https://atlassian.design/foundations/motion
- Fluent 2 motion：https://fluent2.microsoft.design/motion ；token：https://github.com/microsoft/fluentui/tree/master/packages/tokens/src/global
- Shopify Polaris motion token：https://github.com/Shopify/polaris/blob/main/polaris-tokens/src/themes/base/motion.ts
- bruta11y〈No scrolljacking, please〉：https://www.bruta11y.com/no-scrolljacking-please （存檔：https://web.archive.org/web/20241207133228/https://www.bruta11y.com/no-scrolljacking-please ）
- WCAG 2.3.3：https://www.w3.org/WAI/WCAG21/Understanding/animation-from-interactions.html
- MDN browser-compat-data：https://github.com/mdn/browser-compat-data
- web.dev〈Animations guide〉：https://web.dev/articles/animations-guide
- idealo技術部落格：https://medium.com/idealo-tech-blog/how-to-build-css-animations-without-sacrificing-the-inp-0fd3db4f0064
- web.dev〈Web Vitals〉：https://web.dev/articles/vitals
- Webflow〈GSAP is now 100% free〉：https://webflow.com/blog/gsap-becomes-free
- ThoughtWorks Technology Radar：Lenis：https://www.thoughtworks.com/radar/languages-and-frameworks/lenis
- CSS-Tricks：https://css-tricks.com/lets-make-one-of-those-fancy-scrolling-animations-used-on-apple-product-pages/

[^1]: WWDC影片的內容依當時的筆記整理，2026-11-17沒有重看影片。
[^2]: 這兩個數字只當方向參考，沒有拿來當依據。
[^3]: 這張表在2026-10-01版的資料裡，Firefox的捲動驅動動畫還只有預覽版；8.1.9版改列為159。
[^4]: bundlephobia量的整包min＋gzip大小（AutoAnimate 0.10.2、@vueuse/motion 3.0.3、motion-v 2.12.0，2026-11-17查）；有tree-shaking時實際打包會比較小。
