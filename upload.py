"""
Deploy por FTPS de una carpeta estatica (por defecto "out").

1) Comprime la carpeta en un zip.
2) Sube por FTPS (FTP sobre TLS) el zip y un unzipper PHP de un solo uso,
   ambos con un nombre aleatorio que cambia en cada deploy.
3) Llama al unzipper por POST con un token aleatorio: descomprime en su
   carpeta y se borra a si mismo junto con el zip.
4) Verifica por FTP que no quedaron restos (y si quedaron, los borra).

No queda ningun endpoint fijo en el server ni ninguna clave en el repo:
el token se genera en cada deploy y muere con el.

Variables (en .env, ver .env.example):
  FTP_HOST, FTP_USER, FTP_PASSWORD
  FTP_REMOTE_DIR   carpeta destino en el FTP (ej: public_html o public_html/subweb)
  SITE_URL         URL publica de esa carpeta (ej: https://sitio.com/subweb)
  BUILD_DIR        carpeta local a subir (opcional, default: out)
  CLEANUP_FILES    archivos viejos a borrar en FTP_REMOTE_DIR, separados por coma (opcional)
"""
import ftplib
import hashlib
import os
import secrets
import sys
import urllib.error
import urllib.parse
import urllib.request
import zipfile

HERE = os.path.dirname(os.path.abspath(__file__))
UNZIPPER_TEMPLATE = os.path.join(HERE, "deploy_unzipper.php")
# El "enviando 100%" sale enseguida porque el sistema operativo bufferea casi
# todo el archivo; el server lo sigue recibiendo despues (este hosting va a
# ~50 KB/s). El timeout tiene que cubrir ese drenaje completo.
FTP_TIMEOUT = 900


def load_env(path=".env"):
    """Loader minimo de .env (sin dependencias externas)."""
    if not os.path.exists(path):
        return
    with open(path, "r", encoding="utf-8") as f:
        for line in f:
            line = line.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            key, _, value = line.partition("=")
            os.environ.setdefault(key.strip(), value.strip())


def require_env(key):
    value = os.environ.get(key)
    if not value:
        raise SystemExit(f"Falta la variable '{key}'. Configurala en .env (ver .env.example).")
    return value


def zip_folder(folder_path, zip_path):
    if not os.path.isdir(folder_path):
        raise SystemExit(f"No existe la carpeta '{folder_path}'. Corre el build primero.")
    with zipfile.ZipFile(zip_path, "w", zipfile.ZIP_DEFLATED) as zipf:
        for root, _, files in os.walk(folder_path):
            for file in files:
                full_path = os.path.join(root, file)
                zipf.write(full_path, os.path.relpath(full_path, folder_path))
    print(f"'{folder_path}' comprimida en '{zip_path}' ({os.path.getsize(zip_path) // 1024} KB).")


def connect():
    ftp = ftplib.FTP_TLS(require_env("FTP_HOST"), timeout=FTP_TIMEOUT)
    ftp.login(require_env("FTP_USER"), require_env("FTP_PASSWORD"))
    ftp.prot_p()  # cifra tambien el canal de datos
    return ftp


def upload(ftp, local_path, remote_path):
    size = os.path.getsize(local_path)
    sent, last = [0], [-1]

    def progress(block):
        sent[0] += len(block)
        pct = sent[0] * 100 // size if size else 100
        if pct // 10 != last[0] // 10:
            print(f"  enviando {os.path.basename(remote_path)}: {pct}%", flush=True)
            last[0] = pct

    with open(local_path, "rb") as f:
        ftp.storbinary(f"STOR {remote_path}", f, callback=progress)
    remote_size = ftp.size(remote_path)
    if remote_size != size:
        raise SystemExit(f"Subida incompleta de {remote_path}: {remote_size} de {size} bytes.")
    print(f"  {os.path.basename(remote_path)} confirmado en el server ({size // 1024} KB).")


def delete_if_exists(ftp, remote_path):
    try:
        ftp.delete(remote_path)
        return True
    except ftplib.error_perm:
        return False
    except ftplib.all_errors as e:
        print(f"AVISO: no se pudo revisar/borrar {remote_path} ({e}). Borralo a mano.")
        return False


def call_unzipper(url, token):
    data = urllib.parse.urlencode({"token": token}).encode()
    req = urllib.request.Request(url, data=data, headers={"User-Agent": "etec-deploy/1.0"})
    try:
        with urllib.request.urlopen(req, timeout=300) as response:
            return response.status, response.read().decode("utf-8", errors="replace")
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode("utf-8", errors="replace")


def main():
    load_env()

    build_dir = os.environ.get("BUILD_DIR", "out")
    remote_dir = require_env("FTP_REMOTE_DIR").strip("/")
    site_url = require_env("SITE_URL").rstrip("/")
    cleanup = [f.strip() for f in os.environ.get("CLEANUP_FILES", "").split(",") if f.strip()]

    tag = secrets.token_hex(12)
    token = secrets.token_urlsafe(32)
    zip_name = f"deploy-{tag}.zip"
    php_name = f"deploy-{tag}.php"
    local_zip = os.path.join(os.getcwd(), zip_name)
    local_php = os.path.join(os.getcwd(), php_name)

    with open(UNZIPPER_TEMPLATE, "r", encoding="utf-8") as f:
        php = f.read().replace("__TOKEN_HASH__", hashlib.sha256(token.encode()).hexdigest()).replace("__ZIP_NAME__", zip_name)

    try:
        zip_folder(build_dir, local_zip)
        with open(local_php, "w", encoding="utf-8") as f:
            f.write(php)

        ftp = connect()
        status, body = None, ""
        try:
            upload(ftp, local_zip, f"{remote_dir}/{zip_name}")
            upload(ftp, local_php, f"{remote_dir}/{php_name}")

            status, body = call_unzipper(f"{site_url}/{php_name}", token)
            print(f"Unzipper: HTTP {status} - {body.strip()[:300]}")
        finally:
            # El unzipper se borra solo; si algo fallo, limpiamos igual.
            leftovers = [n for n in (zip_name, php_name) if delete_if_exists(ftp, f"{remote_dir}/{n}")]
            if leftovers:
                print(f"Borrados restos en el server: {', '.join(leftovers)}")
            if status == 200:
                for name in cleanup:
                    if delete_if_exists(ftp, f"{remote_dir}/{name}"):
                        print(f"Borrado archivo viejo: {remote_dir}/{name}")
            try:
                ftp.quit()
            except Exception:
                ftp.close()
    finally:
        for p in (local_zip, local_php):
            if os.path.exists(p):
                os.remove(p)

    if status != 200 or not body.startswith("OK"):
        sys.exit("El deploy NO se completo (ver respuesta del unzipper arriba).")
    print("Deploy completo.")


if __name__ == "__main__":
    main()
