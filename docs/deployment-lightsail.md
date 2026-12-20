# 部署到 Lightsail（GitHub Actions → AWS Systems Manager）

正式環境是一台 Amazon Lightsail 主機（Ubuntu 24.04，區域 `ap-southeast-2`），用 docker compose 跑三個服務：`app`（用這個 repo 的 `Dockerfile` 建置，nginx＋php-fpm，容器內聽 8080）、`db`（`postgres:18-alpine`）、`caddy`（對外的 HTTPS）。原本的 Cloud Run 部署已經停用，紀錄留在 [`deployment-gcp.md`](deployment-gcp.md)。

這個 repo 裡的部分：

- `.github/workflows/deploy-lightsail.yml`：push 到 `main`（只改文件的除外）、每週二排程、手動執行時觸發。用部署專用 IAM 使用者的 access key 呼叫 Systems Manager Run Command，叫主機執行部署腳本，等它跑完、把主機的輸出印在 Actions 日誌，主機失敗 job 就失敗。
- `deploy/lightsail/deploy.sh`：主機上的部署腳本。切到這次的 commit → `docker compose build --pull app` → `php artisan migrate --force` → `php artisan db:seed --class=ReferenceDataSeeder --force` → 換 app 容器 → 確認 `/up` 回 200。各項檢查與為什麼這樣做寫在檔案開頭。

不在 repo 裡、只在主機上的：`/opt/mdg/compose.yml`、`/opt/mdg/app.env`、`/opt/mdg/db.env`（應用程式的環境變數與密鑰都在這兩個 env 檔，不經過 GitHub）。主機不開放外部 SSH，只能從 Lightsail 主控台的瀏覽器 SSH 登入，這個設計維持不變：部署走的是主機上的 SSM Agent 主動連出去接指令，不需要開任何連入的埠。

**為什麼用 access key、不用 OIDC**：用 GitHub OIDC 換短期憑證比較好（GitHub 裡不存長期金鑰），但 AWS 帳號目前是免費方案，不能建立 IAM identity provider，帳號暫時不升級。所以先用一個權限只夠部署的 IAM 使用者（§3.4），帳號升級後照 §6 改回 OIDC。

## 1. 部署流程與要知道的事

1. workflow 確認設定齊全，驗證要部署的 commit 是完整的 40 字元 SHA（push 與排程用觸發的 commit，手動執行可以填 `ref`）。
2. 用 access key 對受管節點送出一個 `AWS-RunShellScript` 指令。
3. 主機上（SSM Agent 以 root 執行）：以 `ubuntu` 身分 `git fetch` main，確認這個 SHA 在 main 的歷史裡，從**那個 commit** 取出 `deploy/lightsail/deploy.sh`，以 `ubuntu` 身分執行。
4. `deploy.sh`：checkout → 檢查 compose 設定 → 建映像檔 → migrate → seeder → 換 app 容器 → `/up`。
5. workflow 每 10 秒查一次結果，印出主機的 stdout／stderr。

- **換容器時會斷線幾秒**：單台主機、沒有藍綠部署，`docker compose up -d --force-recreate app` 是先停舊容器再起新容器，這段時間 caddy 連不到 app〔推論，來自 compose 的行為〕。新舊兩版不會同時接請求。映像檔跟正在跑的一樣時（例如重跑同一個 commit）不換容器。
- **migration 跑完到新容器起來之間，舊容器在新結構上接流量**：跟原本 Cloud Run 一樣，結構變更照 [`zero-downtime-migrations.md`](zero-downtime-migrations.md) 分次上線。
- **新容器 `/up` 沒過時不會自動退回**：job 失敗、日誌留在主機，這時正式環境跑的是沒通過檢查的新版，照 §5 退版。build、migrate、seeder 失敗時舊容器沒有動。
- **公開日誌**：這個 repo 是公開的，Actions 日誌任何人都看得到。workflow 遮蔽受管節點 ID 與 AWS 帳號 ID、不印 command ID；migrate／seeder 失敗的錯誤訊息（可能含 SQL 與資料）和 app 容器日誌（含使用者 IP）只寫在主機上的 `~ubuntu/mdg-deploy-logs/<時間>-<SHA>/`，Actions 只印路徑。主機上只留最近 20 次。
- **取消 workflow 不會停掉主機上的部署**：SSM 指令送出後就在主機上跑完；部署用的 IAM 使用者刻意沒有 `ssm:CancelCommand` 權限。
- **`build --pull` 每次都會向 Docker Hub 查基底映像檔**：Docker Hub 暫時拒絕（例如 429 Too Many Requests）時建置失敗、舊容器不動，過一陣子重跑就好。
- **這套 workflow 部署不了比它更早的 commit**：腳本取自要部署的 commit，沒有 `deploy/lightsail/deploy.sh` 的 commit 會被拒絕。
- **每天同步 GitHub（`php artisan github:sync-repos`）不在這個 workflow 裡**：Cloud Run 時期由 Cloud Scheduler 觸發；Lightsail 上由主機 `ubuntu` 使用者的 crontab 每天跑一次 `cd /opt/mdg && docker compose run --rm app php artisan github:sync-repos`，用的是當下 compose 建好的 app 映像，所以部署後自動跟著新版。

## 2. 主機上的前提

從 Lightsail 主控台 → 執行個體 → **Connect using SSH** 登入後確認（指令都是唯讀的）：

| 項目 | 確認方式 | 要看到 |
| --- | --- | --- |
| checkout 屬於 `ubuntu` | `stat -c %U /opt/mdg/app` | `ubuntu` |
| checkout 沒有本機改動 | `sudo -u ubuntu git -C /opt/mdg/app status --porcelain` | 沒有輸出 |
| remote 是這個公開 repo | `sudo -u ubuntu git -C /opt/mdg/app remote get-url origin` | `https://github.com/jerryyehself/my-dev-grid.git` |
| `ubuntu` 能用 docker | `sudo -u ubuntu docker compose version` | 版本號，沒有 permission denied |
| compose 的 app 從 checkout 建置 | `cd /opt/mdg && sudo -u ubuntu docker compose config --services` | 有 `app`、`db`；`compose.yml` 裡 app 的 `build` 指向 `./app` |
| 工具 | `command -v git flock python3` | 三個都有路徑（Ubuntu 24.04 預設都有） |

- 第一次部署後 checkout 會停在 detached HEAD（直接 checkout 某個 SHA），這是預期的。之後不要在主機上手動 `git pull`；要部署哪個版本一律走 workflow。
- `deploy.sh` 不會啟動或重建 `db`、`caddy`（compose 指令都帶 `--no-deps`），`db` 沒在跑時會直接失敗。

## 3. AWS 一次性設定

以下都在 AWS 主控台操作，區域選 **Asia Pacific (Sydney) `ap-southeast-2`**（跟主機同一區）。`<ACCOUNT_ID>`（12 位數帳號 ID）、`<MANAGED_INSTANCE_ID>`（`mi-` 開頭）換成實際的值；這些值、activation code、access key 都不寫進這個 repo、issue 或 PR。

### 3.1 建立給 SSM Agent 用的服務角色

Lightsail 主機不是 EC2 執行個體，要用「hybrid activation」註冊成 Systems Manager 的受管節點，註冊時需要一個讓 Systems Manager 扮演的服務角色。

1. IAM 主控台 → 左側 **Roles** → **Create role**。
2. **Trusted entity type** 選 **AWS service**；**Use cases for other AWS services** 選 **Systems Manager**，再點下面出現的 **Systems Manager** → **Next**。
3. 搜尋 `AmazonSSMManagedInstanceCore`，勾選 → **Next**。
4. **Role name** 填 `SSMServiceRole-mdg`（名稱自訂，記下來）→ **Create role**。

來源：[Create the IAM service role required for Systems Manager in hybrid and multicloud environments](https://docs.aws.amazon.com/systems-manager/latest/userguide/hybrid-multicloud-service-role.html)

（也可以不建這個角色，下一步選「Use the default role created by the system」，由 AWS 建立 `AmazonEC2RunCommandRoleForManagedInstances`。）

### 3.2 建立 hybrid activation

1. Systems Manager 主控台（右上角確認是 Sydney）→ 左側 **Hybrid Activations** → **Create activation**（第一次用時按鈕叫 **Create an Activation**）。
2. **Activation description**：例如 `mdg lightsail`；**Instance limit**：`1`。
3. **IAM role**：選 **Select an existing custom IAM role that has the required permissions**，選 3.1 的角色（或選預設角色）。
4. **Activation expiry date**：預設 24 小時，最長 30 天；只要在到期前完成 3.3 就好，到期不影響已經註冊的主機。
5. **Default instance name**：例如 `mdg-lightsail`（之後在主控台看得到的名字）。
6. **Create activation** → 頁面上方立刻顯示 **Activation Code** 與 **Activation ID**。**兩個都複製下來**，離開頁面就看不到了（遺失只能重建）。這兩個值是註冊用的憑證。

來源：[Create a hybrid activation to register nodes with Systems Manager](https://docs.aws.amazon.com/systems-manager/latest/userguide/hybrid-activation-managed-nodes.html)

### 3.3 在主機上安裝／註冊 SSM Agent

從 Lightsail 主控台的瀏覽器 SSH 登入主機。

1. 先看 SSM Agent 是不是已經裝了。AWS 文件說 EC2 的 Ubuntu 24.04 AMI 預設用 snap 裝好 SSM Agent，但沒有寫 Lightsail 的 Ubuntu 映像檔有沒有〔未驗證〕，所以先確認：

   ```bash
   snap list amazon-ssm-agent
   systemctl status snap.amazon-ssm-agent.amazon-ssm-agent.service --no-pager
   uname -m   # x86_64 → 下面的網址用 amd64
   ```

2. **有 snap 版**（`snap list` 列出 `amazon-ssm-agent`）：停掉、註冊、再啟動。`<CODE>`、`<ID>` 換成 3.2 複製的值：

   ```bash
   sudo systemctl stop snap.amazon-ssm-agent.amazon-ssm-agent.service
   sudo /snap/amazon-ssm-agent/current/amazon-ssm-agent -register -code "<CODE>" -id "<ID>" -region "ap-southeast-2"
   sudo systemctl start snap.amazon-ssm-agent.amazon-ssm-agent.service
   ```

   **沒有裝**：用 AWS 的安裝工具 `ssm-setup-cli`（會驗證簽章、安裝並註冊；要從跟 activation 同一個區域下載）：

   ```bash
   mkdir -p /tmp/ssm
   curl https://amazon-ssm-ap-southeast-2.s3.ap-southeast-2.amazonaws.com/latest/debian_amd64/ssm-setup-cli -o /tmp/ssm/ssm-setup-cli
   sudo chmod +x /tmp/ssm/ssm-setup-cli
   sudo /tmp/ssm/ssm-setup-cli -register -activation-code "<CODE>" -activation-id "<ID>" -region "ap-southeast-2"
   ```

3. 回 Systems Manager 主控台 → 左側 **Fleet Manager**（受管節點清單）→ 找到 3.2 取的名字，**Node ID** 是 `mi-` 開頭、**SSM Agent ping status** 是 **Online**。**複製這個 `mi-` ID**，就是 §3.5 的 `SSM_INSTANCE_ID`。

來源：[Install SSM Agent on hybrid Linux nodes](https://docs.aws.amazon.com/systems-manager/latest/userguide/hybrid-multicloud-ssm-agent-install-linux.html)、[Find AMIs with the SSM Agent preinstalled](https://docs.aws.amazon.com/systems-manager/latest/userguide/ami-preinstalled-agent.html)

- hybrid 受管節點用 standard tier 就夠（Run Command 不需要 advanced tier）。
- 註冊後 SSM Agent 以 root 執行指令；部署指令一開始就用 `sudo -u ubuntu -H` 降成 `ubuntu`（checkout 屬於 `ubuntu`，用 root 跑 git 會在裡面留下 root 擁有的檔案）。

### 3.4 建立部署用的 IAM 使用者與 access key

1. IAM 主控台 → 左側 **Users** → **Create user**。
2. **User name**：`mdg-github-deploy`。**不要**勾「Provide user access to the AWS Management Console」（這個使用者只給程式用，不能登入主控台）→ **Next**。
3. **Set permissions** 頁：選 **Attach policies directly**，**不要勾任何政策** → **Next** → **Create user**。
4. 打開這個使用者 → **Permissions** 分頁 → **Add permissions** → **Create inline policy** → 切到 **JSON**，整份換成下面這份 → **Next** → **Policy name**：`mdg-deploy-run-command` → **Create policy**：

   ```json
   {
     "Version": "2012-10-17",
     "Statement": [
       {
         "Sid": "SendDeployCommandToTheHostOnly",
         "Effect": "Allow",
         "Action": "ssm:SendCommand",
         "Resource": [
           "arn:aws:ssm:ap-southeast-2:<ACCOUNT_ID>:managed-instance/<MANAGED_INSTANCE_ID>",
           "arn:aws:ssm:ap-southeast-2::document/AWS-RunShellScript"
         ]
       },
       {
         "Sid": "ReadDeployResult",
         "Effect": "Allow",
         "Action": [
           "ssm:GetCommandInvocation",
           "ssm:ListCommandInvocations"
         ],
         "Resource": "*"
       }
     ]
   }
   ```

   - `ssm:SendCommand` 同時檢查「對哪台主機」與「用哪份文件」，兩個都要列；`AWS-RunShellScript` 是 AWS 擁有的文件，ARN 的帳號欄位留空。
   - `GetCommandInvocation`、`ListCommandInvocations` 不支援指定資源，只能寫 `*`；它們只能讀指令結果，不能執行任何東西。workflow 只用到 `GetCommandInvocation`，`ListCommandInvocations` 留給在主控台／CLI 查紀錄用，不需要可以拿掉。
   - 刻意沒有 `ssm:CancelCommand`、`ssm:StartSession`、任何 IAM、EC2 或 Lightsail 權限。要注意的是：拿到這把 key 的人可以在這台主機上**以 root 執行任意指令**（這就是 `AWS-RunShellScript` 的用途），所以它跟主機的 root 密碼一樣要保管好，外洩照 §3.7 處理。

5. 同一個使用者 → **Security credentials** 分頁 → **Access keys** 區塊 → **Create access key**。
6. **Access key best practices & alternatives** 頁：用途選 **Other** → **Next**。
7. （選填）**Description tag value**：例如 `github-actions-deploy` → **Create access key**。
8. **Retrieve access keys** 頁：複製 **Access key ID**，按 **Show** 複製 **Secret access key**（只會顯示這一次）→ 直接貼到 §3.5 的 GitHub secrets，不要另存檔案、不要貼到聊天或 issue → **Done**。

來源：[Create an IAM user for workloads that can't use IAM roles](https://docs.aws.amazon.com/IAM/latest/UserGuide/getting-started-workloads.html)、[How an IAM administrator can manage IAM user access keys](https://docs.aws.amazon.com/IAM/latest/UserGuide/access-keys-admin-managed.html)、[Actions, resources, and condition keys for AWS Systems Manager](https://docs.aws.amazon.com/service-authorization/latest/reference/list_awssystemsmanager.html)

### 3.5 設定 GitHub secrets 與 variables

GitHub repo → **Settings** → **Secrets and variables** → **Actions**。

**Secrets** 分頁 → **New repository secret**，新增三個：

| 名稱 | 值 |
| --- | --- |
| `SSM_INSTANCE_ID` | §3.3 第 3 步複製的 `mi-` ID |
| `AWS_ACCESS_KEY_ID` | §3.4 第 8 步的 Access key ID |
| `AWS_SECRET_ACCESS_KEY` | §3.4 第 8 步的 Secret access key |

**Variables** 分頁 → **New repository variable**，新增一個：

| 名稱 | 值 |
| --- | --- |
| `AWS_REGION` | `ap-southeast-2` |

- 受管節點 ID 放 secret、不放 variable：Actions 日誌是公開的，variable 的值會在每個步驟開頭原文印出，只有 secret 會被自動遮蔽。
- `AWS_REGION` 設好之前，workflow 的 job 會直接跳過（顯示 skipped，不是失敗）。secrets 不能拿來在 job 的 `if` 判斷，所以 `AWS_REGION` 設了、三個 secrets 還缺時，第一步「Check configuration」會失敗並列出缺哪個。建議先設三個 secrets，最後才設 `AWS_REGION`。
- 原本 Cloud Run 用的 `GCP_*`、`CLOUD_RUN_*` 等變數已經沒有 workflow 讀，要刪可以刪。

### 3.6 第一次執行

1. 先做 §2 的檢查。
2. GitHub repo → **Actions** → **Deploy to Lightsail** → **Run workflow** → 分支選 `main`、`ref` 留空 → **Run workflow**。
3. 「Wait for deploy result」展開「主機輸出（stdout）」，最後一行是 `完成：正式環境跑的是 <SHA>` 就成功。失敗時看 `::error::` 那行與主機輸出裡的日誌路徑，到主機上看日誌檔。

### 3.7 access key 外洩時、定期更換

懷疑外洩（例如出現在日誌、聊天、commit 裡）時，**先停用、再換新**：

1. IAM 主控台 → **Users** → `mdg-github-deploy` → **Security credentials** → **Access keys** → 那把 key 的 **Actions** → **Deactivate** → 確認。停用後立刻不能再呼叫 AWS API（部署 workflow 也會失敗，這是預期的）。
2. 看它被用來做過什麼：CloudTrail 主控台（區域 Sydney）→ **Event history** → **Lookup attributes** 選 **AWS access key**、填那把 key 的 ID。正常只會看到 `SendCommand`、`GetCommandInvocation`（與 `GetCallerIdentity`）；有不是 workflow 送的 `SendCommand`，代表有人在主機上執行過指令，主機要當成被入侵處理（在 Systems Manager → **Run Command** → **Command history** 看當時送了什麼指令）。Event history 只保留 90 天。
3. 同一個頁面 **Create access key**（同 §3.4 第 5～8 步），把 GitHub 的 `AWS_ACCESS_KEY_ID`、`AWS_SECRET_ACCESS_KEY` 換成新的值。
4. 手動執行一次 workflow（§3.6 第 2 步）確認新 key 能用。
5. 舊 key：**Actions** → **Delete**，輸入 key ID 確認。

沒有外洩的定期更換（建議至少每年一次）：先建第二把 key（一個使用者最多兩把）→ 換掉 GitHub secrets → 手動跑一次 workflow 確認 → 看舊 key 的 **Last used** 不再更新後，停用、再刪除舊 key。

來源：[Update access keys](https://docs.aws.amazon.com/IAM/latest/UserGuide/id-credentials-access-keys-update.html)、[How an IAM administrator can manage IAM user access keys](https://docs.aws.amazon.com/IAM/latest/UserGuide/access-keys-admin-managed.html)、[Viewing recent management events with the console](https://docs.aws.amazon.com/awscloudtrail/latest/userguide/view-cloudtrail-events-console.html)

## 4. 不經 GitHub 手動部署

只在 GitHub Actions 或 AWS 不能用時才這樣做。從 Lightsail 瀏覽器 SSH 登入，照 workflow 的做法，先把腳本從要部署的 commit 複製出來再執行（不要直接跑 checkout 裡的檔案，原因見 `deploy.sh` 開頭）：

```bash
SHA=<40 字元的 commit SHA>
sudo -u ubuntu -H git -C /opt/mdg/app fetch origin +refs/heads/main:refs/remotes/origin/main
sudo -u ubuntu -H git -C /opt/mdg/app show "$SHA:deploy/lightsail/deploy.sh" > /tmp/mdg-deploy.sh
chmod 0644 /tmp/mdg-deploy.sh
cd /opt/mdg && sudo -u ubuntu -H bash /tmp/mdg-deploy.sh "$SHA"
```

## 5. 退版

### 5.1 程式退版：重新部署上一版的 commit

1. 找出上一版的 commit SHA：上一次成功的「Deploy to Lightsail」run 的摘要第一行（`部署 <SHA>`），或上一個版本 tag 指到的 commit（`git rev-list -n 1 vX.Y.Z`）。
2. GitHub repo → **Actions** → **Deploy to Lightsail** → **Run workflow** → 分支選 `main`、`ref` 填那個 40 字元 SHA → **Run workflow**。
3. 確認 run 成功、主機輸出最後一行是那個 SHA。

這會用那一版的程式重新建映像檔、跑那一版的 `migrate` 與 seeder、換容器。

- **資料庫不會跟著退**：`migrate --force` 只會往前跑，那一版程式沒有的 migration 不會被還原；seeder 只補不刪。所以退回去的舊程式要能跑在**目前的**結構上，這只有照 [`zero-downtime-migrations.md`](zero-downtime-migrations.md) §3 分次部署時才成立（§6.1）。結構本身要改回去的話是往前修，寫一支新的 migration（§6.2）。
- **退版會被下一次部署蓋掉**：退版之後，任何合進 `main` 的 PR、每週排程、不帶 `ref` 的手動執行，都會把 `main` 最新的 commit（可能還帶著問題）部署上去。修好之前先停用 workflow（Actions → Deploy to Lightsail → 右上 `…` → **Disable workflow**，或 `gh workflow disable deploy-lightsail.yml --repo jerryyehself/my-dev-grid`），修好再啟用。
- 部署失敗時要不要退版：build、migrate、seeder 失敗時舊容器沒有動，不用退版（migrate 失敗前已經跑完的 migration 會留著，跟 Cloud Run 時期一樣）；換上新容器之後 `/up` 沒過，新容器已經在接流量，照上面退版。
- 只能退到含有 `deploy/lightsail/deploy.sh` 的 commit（§1）。

### 5.2 會刪資料的 migration：先備份

步驟與時機見 [`zero-downtime-migrations.md`](zero-downtime-migrations.md) §6.3。

## 6. 之後改用 OIDC

AWS 帳號離開免費方案、可以建立 IAM identity provider 之後，改成 GitHub OIDC，GitHub 裡就不用存長期金鑰：

1. IAM 主控台 → **Identity providers** → **Add provider** → **OpenID Connect**；**Provider URL** `https://token.actions.githubusercontent.com`、**Audience** `sts.amazonaws.com` → **Add provider**。
2. IAM → **Roles** → **Create role** → **Web identity** → Identity provider 選 `token.actions.githubusercontent.com`、Audience `sts.amazonaws.com`、GitHub organization `jerryyehself`、repository `my-dev-grid`、branch `main` → 不選政策 → 取名（例如 `mdg-github-deploy`）→ **Create role**。
3. 角色的信任政策換成精確比對 `main`：

   ```json
   {
     "Version": "2012-10-17",
     "Statement": [
       {
         "Effect": "Allow",
         "Principal": {
           "Federated": "arn:aws:iam::<ACCOUNT_ID>:oidc-provider/token.actions.githubusercontent.com"
         },
         "Action": "sts:AssumeRoleWithWebIdentity",
         "Condition": {
           "StringEquals": {
             "token.actions.githubusercontent.com:aud": "sts.amazonaws.com",
             "token.actions.githubusercontent.com:sub": "repo:jerryyehself/my-dev-grid:ref:refs/heads/main"
           }
         }
       }
     ]
   }
   ```

   push、排程、手動執行都在 `main` 上，`sub` 都是這個值。job 不要設 `environment:`，設了 `sub` 會變成 `repo:…:environment:<名稱>`。2026-07-15 之後建立、或啟用了 immutable subject claims 的 repo，`sub` 會含 owner／repo 的數字 ID，這個 repo 在那之前建立，沒啟用就維持上面的格式。
4. 角色加上 §3.4 第 4 步同一份 inline policy；複製角色 ARN，設成 repository variable `AWS_DEPLOY_ROLE_ARN`。
5. workflow：job 的 `permissions` 加 `id-token: write`；`configure-aws-credentials` 改用 `role-to-assume: ${{ vars.AWS_DEPLOY_ROLE_ARN }}`，拿掉 access key 兩個輸入與「Check configuration」裡對 secrets 的檢查。
6. 確認 OIDC 部署成功後：刪掉 GitHub 的兩個 secrets，IAM 使用者 `mdg-github-deploy` 的 access key 停用、刪除，再刪掉這個使用者。

來源：[GitHub Docs: Configuring OpenID Connect in Amazon Web Services](https://docs.github.com/en/actions/how-tos/secure-your-work/security-harden-deployments/oidc-in-aws)、[GitHub Docs: OpenID Connect reference](https://docs.github.com/en/actions/reference/security/oidc)、[Create an OpenID Connect (OIDC) identity provider in IAM](https://docs.aws.amazon.com/IAM/latest/UserGuide/id_roles_providers_create_oidc.html)、[Create a role for OpenID Connect federation (console)](https://docs.aws.amazon.com/IAM/latest/UserGuide/id_roles_create_for-idp_oidc.html)

## 7. 驗證範圍

這套流程在 repo 這邊做過的檢查：actionlint、zizmor、shellcheck、`bash -n`；`deploy.sh` 在本機 Docker 上用一個假的 compose 專案（app／db／caddy 三個服務，app 換成會依標記檔失敗的小映像檔）跑過成功、重跑、退版與各種失敗情況；workflow 的設定檢查、commit 驗證與等待迴圈用假的輸入與假的 `aws` 指令跑過。**沒有在真正的 AWS 帳號或 Lightsail 主機上跑過**：access key、IAM 政策、SSM 送指令與 Lightsail 上的 SSM Agent，都要等 §3 設定完、第一次執行時才會驗證到。

AWS 文件在 2026-12-20 查核過；主控台的按鈕名稱可能會改，以當時畫面為準。
