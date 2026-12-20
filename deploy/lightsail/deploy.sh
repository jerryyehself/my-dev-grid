#!/usr/bin/env bash
#
# 正式環境（Lightsail 主機）的部署腳本：把 /opt/mdg/app 這份 checkout 切到指定的
# commit，用它建 app 映像檔，跑 migration 與預設資料 seeder，再換掉 app 容器，
# 最後確認 /up 回 200。
#
# 平常由 .github/workflows/deploy-lightsail.yml 透過 AWS Systems Manager
# Run Command 執行：SSM Agent 以 root 執行指令，workflow 的指令先用 git 取出
# 「要部署的那個 commit」裡的這支腳本，再用 `sudo -u ubuntu -H` 降成 ubuntu 執行，
# 所以 git 與 docker compose 都是以 ubuntu 身分操作（checkout 屬於 ubuntu，
# 用 root 跑 git 會在裡面留下 root 擁有的檔案）。設定與手動執行方式見
# docs/deployment-lightsail.md。
#
# 順序跟原本的 Cloud Run 部署相同：migrate → seeder → 換容器。
# migration 跑完到新容器起來之間，舊容器還在用新的資料庫結構接流量，
# 所以結構變更一樣要照 docs/zero-downtime-migrations.md 分次上線。
# 換容器時（`up -d` 停舊的、起新的）會有幾秒連不上，這台主機沒有藍綠部署。
#
# 可以重跑：同一個 commit 再跑一次，checkout 不變、映像檔走快取、migration 與
# seeder 沒有新東西可做（seeder 本來就可以重跑）、app 容器已經在跑同一個映像檔時不重建。
#
# 刻意做的檢查（任何一項不過就停下來、不動正在跑的容器）：
# - 不以 root 執行；要部署的 commit 必須是完整 SHA，且在 origin/main 的歷史裡
# - checkout 有任何本機改動或未追蹤的檔案就拒絕（不覆蓋手動改過的東西）
# - compose 的 app 服務必須從這份 checkout 建置；db 必須已經在跑
#   （所有 compose 指令都帶 --no-deps，不會順手重建或重啟 db、caddy）
# 換上新容器之後 /up 沒過時，腳本失敗並保留日誌，但**不會自動退回舊版**：
# 退版做法見 docs/deployment-lightsail.md「退版」。
#
# 輸出會出現在 GitHub Actions 的公開日誌裡，所以 migration／seeder 失敗的訊息
# （可能含 SQL 與資料）和 app 容器的日誌（含使用者 IP）只寫在主機上的日誌檔，
# 這裡只印檔案路徑；映像檔建置的輸出只來自這個公開 repo，失敗時印最後幾行。
#
# Usage（手動執行時也照 workflow 的做法，先把腳本複製出來再跑）：
#   git -C /opt/mdg/app fetch origin +refs/heads/main:refs/remotes/origin/main
#   git -C /opt/mdg/app show <SHA>:deploy/lightsail/deploy.sh > /tmp/mdg-deploy.sh
#   cd /opt/mdg && bash /tmp/mdg-deploy.sh <40 字元的 commit SHA>
# 不要直接跑 checkout 裡的這個檔案：腳本會把 checkout 切到別的 commit，bash 是邊讀
# 邊執行，執行到一半檔案被換掉會跑出不可預期的結果。
#
# 環境變數（只在測試或主機路徑不同時才需要設）：
#   MDG_ROOT             compose.yml 所在目錄，預設 /opt/mdg
#   MDG_APP_DIR          這個 repo 的 checkout，預設 $MDG_ROOT/app
#   MDG_DEPLOY_LOG_DIR   日誌目錄，預設 $HOME/mdg-deploy-logs（只留最近 20 次）
#   MDG_PROBE_ATTEMPTS   /up 最多試幾次，預設 60
#   MDG_PROBE_INTERVAL   每次間隔幾秒，預設 2（預設最多等約 2 分鐘）

set -euo pipefail

MDG_ROOT="${MDG_ROOT:-/opt/mdg}"
APP_DIR="${MDG_APP_DIR:-$MDG_ROOT/app}"
LOG_ROOT="${MDG_DEPLOY_LOG_DIR:-${HOME:?HOME 沒有設定}/mdg-deploy-logs}"
PROBE_ATTEMPTS="${MDG_PROBE_ATTEMPTS:-60}"
PROBE_INTERVAL="${MDG_PROBE_INTERVAL:-2}"
KEEP_LOG_DIRS=20

log() { printf '[deploy %s] %s\n' "$(date -u +%H:%M:%S)" "$*"; }
die() {
  printf '[deploy %s] 失敗：%s\n' "$(date -u +%H:%M:%S)" "$*" >&2
  exit 1
}

# --- 參數與執行環境 ---------------------------------------------------------

[ "$#" -eq 1 ] || die "用法：$0 <40 字元的 commit SHA>"
SHA="$1"
[[ "$SHA" =~ ^[0-9a-f]{40}$ ]] || die "commit 必須是 40 字元的小寫 SHA：$SHA"
[ "$(id -u)" -ne 0 ] || die "不要用 root 執行，改用 ubuntu（sudo -u ubuntu -H $0 $SHA）"
[[ "$PROBE_ATTEMPTS" =~ ^[1-9][0-9]*$ ]] || die "MDG_PROBE_ATTEMPTS 必須是正整數"
[[ "$PROBE_INTERVAL" =~ ^[0-9]+$ ]] || die "MDG_PROBE_INTERVAL 必須是整數"

for cmd in git docker flock python3; do
  command -v "$cmd" >/dev/null 2>&1 || die "找不到 $cmd"
done
docker compose version >/dev/null 2>&1 || die "docker compose 不能用（沒有 compose plugin，或這個使用者不在 docker 群組）"
[ -f "$MDG_ROOT/compose.yml" ] || die "找不到 $MDG_ROOT/compose.yml"
git -C "$APP_DIR" rev-parse --git-dir >/dev/null 2>&1 || die "$APP_DIR 不是 git checkout"

mkdir -p "$LOG_ROOT"
chmod 700 "$LOG_ROOT"

# 同一台主機一次只跑一個部署（workflow 的 concurrency 只管得到 Actions，
# 管不到有人同時在主機上手動跑）。
exec 9>"$LOG_ROOT/.lock"
flock -n 9 || die "另一個部署正在執行（$LOG_ROOT/.lock 被鎖住）"

RUN_DIR="$LOG_ROOT/$(date -u +%Y%m%dT%H%M%SZ)-${SHA:0:12}"
mkdir -p "$RUN_DIR"
log "部署 $SHA，日誌目錄 $RUN_DIR"

cd "$MDG_ROOT"

# --- 1. checkout ----------------------------------------------------------------

log "1/6 取得 origin/main 並切到 $SHA"
git -C "$APP_DIR" fetch --quiet --no-tags origin '+refs/heads/main:refs/remotes/origin/main' \
  || die "git fetch 失敗"
git -C "$APP_DIR" cat-file -e "$SHA^{commit}" 2>/dev/null \
  || die "找不到 commit $SHA"
git -C "$APP_DIR" merge-base --is-ancestor "$SHA" refs/remotes/origin/main \
  || die "$SHA 不在 origin/main 的歷史裡，只部署合進 main 的 commit"

dirty="$(git -C "$APP_DIR" status --porcelain)"
if [ -n "$dirty" ]; then
  printf '%s\n' "$dirty" | head -n 20 >&2
  die "$APP_DIR 有本機改動或未追蹤的檔案，先處理掉再部署（git status 看完整清單）"
fi

prev="$(git -C "$APP_DIR" rev-parse HEAD)"
if [ "$prev" != "$SHA" ]; then
  git -C "$APP_DIR" -c advice.detachedHead=false checkout --quiet --detach "$SHA"
fi
[ "$(git -C "$APP_DIR" rev-parse HEAD)" = "$SHA" ] || die "checkout 之後 HEAD 不是 $SHA"
log "checkout：$prev → $SHA"

# --- 2. compose 設定檢查 --------------------------------------------------------

log "2/6 檢查 compose 設定"
# compose config 的輸出含 env_file 展開後的環境變數（密鑰），只經過 pipe、不寫進檔案。
# 讀出兩個值：app 的 build context，以及 build 完的映像檔名稱（compose.yml 有寫
# `image:` 就用它，沒寫就是 compose 預設的「<專案名稱>-app」）。
app_conf="$(docker compose config --format json 2>"$RUN_DIR/compose-config.err" | python3 -I -c '
import json, sys
conf = json.load(sys.stdin)
app = conf["services"].get("app", {})
build = app.get("build") or {}
context = build.get("context", "") if isinstance(build, dict) else build
print(context)
print(app.get("image") or (conf["name"] + "-app"))
')" || die "docker compose config 失敗或讀不到 app 設定（$RUN_DIR/compose-config.err）"
context="$(sed -n 1p <<<"$app_conf")"
image_ref="$(sed -n 2p <<<"$app_conf")"
[ -n "$context" ] || die "compose 的 app 服務沒有 build 設定"
[ "$(realpath -m "$context")" = "$(realpath -m "$APP_DIR")" ] \
  || die "compose 的 app 從 $context 建置，不是 $APP_DIR"
[ -n "$image_ref" ] || die "查不到 app 的映像檔名稱"

running_services="$(docker compose ps --status running --services)" \
  || die "docker compose ps 失敗"
grep -qx db <<<"$running_services" \
  || die "db 服務沒有在跑；這支腳本不會啟動或重建 db，請先手動處理"

# --- 3. 建置映像檔 --------------------------------------------------------------

# --pull：每次都重新拉基底映像檔（php:8.4-fpm-alpine 是浮動 tag），每週排程的
# 重新部署才拿得到 PHP／alpine 的安全修補。
# BUILDX_NO_DEFAULT_ATTESTATIONS=1：不附 provenance attestation。這個映像檔只在本機用，
# 用不到它；附了的話每次建置的映像檔 ID 都不同（attestation 帶時間），下面「已經在跑
# 這個映像檔就不重建容器」的判斷永遠不成立，重跑同一個 commit 也會重啟容器。
log "3/6 建置 app 映像檔（輸出：$RUN_DIR/build.log）"
if ! BUILDX_NO_DEFAULT_ATTESTATIONS=1 docker compose build --pull app >"$RUN_DIR/build.log" 2>&1; then
  tail -n 40 "$RUN_DIR/build.log" >&2 || true
  die "映像檔建置失敗，正在跑的容器沒有動"
fi
new_image_id="$(docker image inspect --format '{{.Id}}' "$image_ref")" \
  || die "查不到剛建好的映像檔 $image_ref"
log "映像檔 $image_ref（${new_image_id:0:19}）"

# --- 4. migration 與預設資料 ---------------------------------------------------

# 用新映像檔開一次性的容器跑（entrypoint 收到參數就直接 exec，不啟動 web server）。
# --no-deps：不讓 compose 順手啟動或重建 db；db 有沒有在跑上面已經確認過。
run_once() {
  local name="$1"
  shift
  if ! docker compose run --rm --no-deps -T app "$@" >"$RUN_DIR/$name.log" 2>&1; then
    die "$name 失敗，舊容器還在接流量；錯誤訊息只留在主機上：$RUN_DIR/$name.log"
  fi
  # 成功時的輸出只有 migration 檔名／seeder 類別名稱，都是 repo 裡公開的內容。
  sed -e 's/^/    /' "$RUN_DIR/$name.log"
}

log "4/6 php artisan migrate --force"
run_once migrate php artisan migrate --force

# 預設資料（分類、述詞）只放在 seeder，migration 之後接著跑，新加的預設資料跟著
# 這次部署進正式環境（docs/conventions/data.md）。可以重跑；失敗就不換容器。
log "5/6 php artisan db:seed --class=ReferenceDataSeeder --force"
run_once seed php artisan db:seed --class=ReferenceDataSeeder --force

# --- 5. 換容器並檢查 ----------------------------------------------------------

# 先看目前的 app 容器是不是已經在跑這個映像檔：是的話不動它（重跑同一個 commit
# 不會中斷服務），不是才換。換的時候一定帶 --force-recreate：實測 compose 只看
# 設定有沒有變，映像檔換了但 compose.yml 沒變時，`up -d` 會回「Running」、留著舊容器。
current_id="$(docker compose ps -q app)" || die "docker compose ps 失敗"
current_image_id=""
if [ -n "$current_id" ]; then
  current_image_id="$(docker inspect --format '{{.Image}}' "$current_id")" \
    || die "查不到目前 app 容器的映像檔"
fi
if [ "$current_image_id" = "$new_image_id" ]; then
  log "6/6 app 容器已經在跑這個映像檔，不重建"
else
  log "6/6 換上新的 app 容器"
  if ! docker compose up -d --no-deps --no-build --force-recreate app >"$RUN_DIR/up.log" 2>&1; then
    die "docker compose up 失敗（$RUN_DIR/up.log）"
  fi
fi

container_id="$(docker compose ps -q app)"
[ -n "$container_id" ] || die "找不到 app 容器"
running_image_id="$(docker inspect --format '{{.Image}}' "$container_id")"
[ "$running_image_id" = "$new_image_id" ] \
  || die "app 容器跑的映像檔（${running_image_id:0:19}）不是剛建好的（${new_image_id:0:19}）"

# 在容器裡用 PHP 打 /up：不依賴主機有沒有把 8080 開出來，也不依賴映像檔裡有 curl。
# /up 要經過 nginx、php-fpm、Laravel 才回 200，而且不查資料庫。
# shellcheck disable=SC2016 # 這段是 PHP，$ 不是給 shell 展開的
probe_php='
ini_set("display_errors", "stderr");
$port = getenv("PORT") ?: "8080";
$ctx = stream_context_create(["http" => ["timeout" => 5, "ignore_errors" => true]]);
@file_get_contents("http://127.0.0.1:" . $port . "/up", false, $ctx);
$headers = function_exists("http_get_last_response_headers")
    ? http_get_last_response_headers()
    : ($http_response_header ?? null);
$status = is_array($headers) ? ($headers[0] ?? "") : "";
echo preg_match("#^HTTP/\S+\s+(\d{3})#", $status, $m) ? $m[1] : "000";
'

code=000
for ((i = 1; i <= PROBE_ATTEMPTS; i++)); do
  code="$(docker compose exec -T app php -r "$probe_php" 2>/dev/null)" || code=000
  if [ "$code" = 200 ]; then
    break
  fi
  if [ "$i" -lt "$PROBE_ATTEMPTS" ]; then
    sleep "$PROBE_INTERVAL"
  fi
done

if [ "$code" != 200 ]; then
  docker compose logs --no-color --tail=300 app >"$RUN_DIR/app.log" 2>&1 || true
  docker inspect --format 'app 容器：status={{.State.Status}} exit={{.State.ExitCode}} restarts={{.RestartCount}}' \
    "$container_id" >&2 || true
  die "GET /up 試了 $PROBE_ATTEMPTS 次，最後一次是 $code；新容器已經換上但沒通過檢查，日誌：$RUN_DIR/app.log。退版見 docs/deployment-lightsail.md「退版」"
fi
log "GET /up → 200（第 $i 次）"

# 只留最近 KEEP_LOG_DIRS 次的日誌目錄（目錄名以 UTC 時間開頭，字典序就是時間順序）。
find "$LOG_ROOT" -mindepth 1 -maxdepth 1 -type d -name '20*' -print0 \
  | sort -z | head -z -n "-$KEEP_LOG_DIRS" | xargs -0 -r rm -rf --

log "完成：正式環境跑的是 $SHA"
