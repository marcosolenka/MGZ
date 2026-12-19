# MGZ — Sistema de Autoatendimento (Totem, Caixa, KDS e Gestão)

O **MGZ** é uma solução interativa voltada para a digitalização e agilidade no processo de atendimento e pedidos em sorveterias e açaiterias. Inspirado nos totens modernos de *fast-food*, integra autoatendimento no totem, controle de caixa, Tela da Cozinha (**KDS**), Painel de Senhas, Dashboards administrativos e Módulo Root.

Documentação completa do projeto disponível na [Wiki do MGZ](https://github.com/marcosolenka/MGZ/wiki).

---

## Arquitetura e Containeres

| Container | Tecnologia | Função | Porta |
| --- | --- | --- | --- |
| `mgz_nginx` | Nginx 1.30 Alpine (Stable) | Proxy reverso (`/` → Frontend, `/api` → PHP, `/assets` → estáticos) + Gzip | `8000` (`NGINX_PORT`) |
| `mgz_frontend` | React 19 + Vite 8 (Node 26 LTS / Nginx 1.30 em prod) | Interface do Totem, Caixa, Admin, Root, KDS e Painel | `5173` (`FRONTEND_PORT`, apenas dev) |
| `mgz_php` | PHP 8.4-FPM Alpine (`ext-mongodb`, `ext-redis`, `opcache`) | API REST e regras de negócio (`pm = ondemand` para VPS) | `9000` (interna) |
| `mgz_mongodb` | MongoDB 7.0 (estável e compatível com kernel 6.19–7.0) | Banco de dados principal (*Source of Truth* — 13 coleções) | `127.0.0.1:27017` |
| `mgz_redis` | Redis 7.4 Alpine (Extended LTS até dez/2029) | Cache em memória do catálogo (TTL 5 min / 300 s + invalidação imediata) | `127.0.0.1:6379` |
| `mgz_elasticsearch` | Elasticsearch 8.19 | Motor de busca textual do catálogo (`mgz_catalog_items`) | `127.0.0.1:9200` |

---

## Pré-requisitos

* [Docker](https://docs.docker.com/get-docker/)
* [Docker Compose](https://docs.docker.com/compose/)

---

## Como Rodar o Projeto

### 1. Clonar o repositório

```bash
git clone https://github.com/marcosolenka/MGZ.git
cd MGZ
```

### 2. Configurar as variáveis de ambiente

```bash
cp .env.example .env
```

> Por padrão, o Nginx é exposto na porta `8000` (`NGINX_PORT=8000`) para evitar conflito com serviços que já utilizem a porta `80` no host. Caso deseje alterar, ajuste `NGINX_PORT` no arquivo `.env`.

### 3. Construir e subir os containeres

```bash
./run up -d --build
```

ou diretamente via Docker Compose:

```bash
docker compose up -d --build
```

Verifique se todos os serviços estão ativos e saudáveis (`healthy`):

```bash
./run ps
```

### 4. Inicializar os bancos de dados (MongoDB, Redis e Elasticsearch)

```bash
./run db:populate
```

Esse comando executa `database/Populate/populate.php` em modo limpo e:
* Limpa o **MongoDB**, cria os índices necessários e insere apenas o **usuário `root` inicial** e o documento mínimo de `SystemSettings` (sem pré-cadastros de cardápio, pedidos, terminais ou agentes);
* Limpa o cache do catálogo no **Redis** (`catalog:*`);
* Recria o índice vazio no **Elasticsearch** (`mgz_catalog_items` com suporte a acentuação e *fuzzy search*).

### 5. Publicação na VPS com Cloudflare Tunnel (opcional)

Para publicar o MGZ na VPS com HTTPS automático sem abrir portas no firewall, o serviço `cloudflared` está configurado com o **profile `tunnel`** em `docker-compose.prod.yml` (assim, ele **não** sobe nos testes locais com `./run up -d` ou `./run up:prod` e não exige token no seu PC):

1. No painel **Cloudflare Zero Trust → Networks → Tunnels**, crie um túnel e copie o **Token**.
2. Em **Public Hostname**, aponte seu domínio para:
   * **Type:** `HTTP`
   * **URL:** `web:80`
3. No `.env` da VPS, preencha:
   ```env
   CLOUDFLARE_TUNNEL_TOKEN=SEU_TOKEN_AQUI
   ```
4. Suba o stack de produção com o túnel:
   ```bash
   ./run up:tunnel
   ```

> No modo produção (`docker-compose.prod.yml`), a porta `8000` do Nginx fica vinculada apenas a `127.0.0.1` (`127.0.0.1:8000:80`), impedindo acesso direto pelo IP público da VPS e garantindo que o tráfego externo passe pela Cloudflare.

### 6. Ambiente de Homologação (`develop`) em paralelo na mesma VPS

Para testar a branch `develop` na mesma VPS sem conflitar portas, containeres, redes ou volumes com a `main`, utilize `COMPOSE_PROJECT_NAME` e portas de host distintas (template pronto em `.env.homolog.example`):

| Serviço | Produção (`main` / `mgz`) | Homologação (`develop` / `mgz_homolog`) |
| --- | --- | --- |
| Nginx (`NGINX_PORT`) | `127.0.0.1:8000` | `127.0.0.1:8001` |
| Frontend dev (`FRONTEND_PORT`) | `127.0.0.1:5173` | `127.0.0.1:5174` |
| MongoDB (`MONGO_HOST_PORT`) | `127.0.0.1:27017` | `127.0.0.1:27018` |
| Redis (`REDIS_HOST_PORT`) | `127.0.0.1:6379` | `127.0.0.1:6380` |
| Elasticsearch (`ELASTICSEARCH_HOST_PORT`) | `127.0.0.1:9200` | `127.0.0.1:9201` |

Passo a passo na VPS:
```bash
git clone -b develop https://github.com/marcosolenka/MGZ.git /opt/MGZ-homolog
cd /opt/MGZ-homolog
cp .env.homolog.example .env
# Edite .env (senhas fortes + CLOUDFLARE_TUNNEL_TOKEN do túnel de homologação)
mkdir -p public/assets/uploads/{branding,categories,products}
sudo chown -R 82:82 public/assets/uploads
chmod +x run
./run up:tunnel
./run db:populate
```
No painel da Cloudflare Zero Trust, crie um túnel (ou hostname) exclusivo para homologação apontando para **`HTTP` → `web:80`** (dentro da rede isolada `mgz_homolog_mgz-network`, `web:80` resolve automaticamente para o `mgz_homolog_nginx`).

---

## Acessando a Aplicação

Com os containeres em execução, acesse pelo navegador:

* **Totem de Autoatendimento (Cliente):** `http://localhost:8000/`
* **Login / Área Restrita (Equipe):** `http://localhost:8000/login` *(acesso direto por URL, sem botão visível no totem)*
* **Módulo Caixa (Balcão):** `http://localhost:8000/caixa` *(requer login `caixa`, `admin` ou `root`)*
* **Módulo Administrativo & Dashboards:** `http://localhost:8000/admin` *(requer login `admin` ou `root`)*
* **Módulo Root (Diagnóstico e Parâmetros):** `http://localhost:8000/root` *(requer login `root`)*
* **Tela da Cozinha (KDS):** `http://localhost:8000/kds`
* **Painel de Senhas (TV Salão):** `http://localhost:8000/painel`

---

## Acesso Inicial (`root`)

Criado automaticamente pelo script `./run db:populate` (altere a senha após o primeiro login ou defina `ROOT_USER`, `ROOT_NAME` e `ROOT_PASSWORD` no `.env`):

| Usuário | Senha padrão | Perfil (`role`) | Permissões |
| --- | --- | --- | --- |
| `root` | `root123` | `root` | Acesso total (Root, Admin/Dashboards, Caixa, KDS e Painel) |

---

## Comandos Úteis (`./run`)

| Comando | Descrição |
| --- | --- |
| `./run up -d` | Sobe todos os containeres em modo desenvolvimento (sem `cloudflared`) |
| `./run up:prod` | Sobe o sistema otimizado para VPS/produção (frontend estático via Nginx, OPcache sem revalidação, sem `cloudflared`) |
| `./run up:tunnel` | Sobe o modo produção junto com o container `cloudflared` (Cloudflare Tunnel via `--profile tunnel`) |
| `./run down` | Para e remove os containeres (incluindo `cloudflared`, mantendo os volumes de dados) |
| `docker compose down -v` | Para os containeres e apaga todos os volumes de dados |
| `./run ps` | Lista o status dos containeres |
| `./run logs [serviço]` | Acompanha os logs (ex.: `./run logs php`, `./run logs web`) |
| `./run db:populate` | Reseta e inicializa MongoDB (apenas `root` + `SystemSettings`), Redis e Elasticsearch |
| `./run db:console` | Abre o console interativo `mongosh` no banco `mgz_development` |
| `./run redis:console` | Abre o `redis-cli` no container do Redis |
| `./run nginx:check` | Valida a sintaxe da configuração do Nginx |
| `./run nginx:reload` | Recarrega a configuração do Nginx sem derrubar o serviço |
| `./run composer <args>` | Executa comandos do Composer dentro de container isolado |
| `./run test` | Executa a suíte de testes PHPUnit |

---

## Testes Rápidos da API (via `curl`)

### Rotas públicas (Totem, Busca, KDS e Painel)

```bash
# Catálogo (consulta Redis primeiro com fallback para MongoDB)
curl http://localhost:8000/api/catalog

# Busca textual no Elasticsearch (suporta busca sem acento e erros de digitação)
curl "http://localhost:8000/api/search?q=acai"
curl "http://localhost:8000/api/search?q=milkshke"

# Fila da Cozinha (KDS) e Painel de Senhas
curl http://localhost:8000/api/kds
curl http://localhost:8000/api/panel
```

### Rotas protegidas por autenticação e perfil (`RF12` / `RNF04`)

```bash
# 1. Autenticar e salvar cookie de sessão
curl -c cookies.txt -X POST -H "Content-Type: application/json" \
  -d '{"user":"admin","password":"admin123"}' \
  http://localhost:8000/api/auth/login

# 2. Consultar Dashboard (requer admin ou root — retorna 401 sem login e 403 para caixa)
curl -b cookies.txt http://localhost:8000/api/dashboard
```
