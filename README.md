# Facubooth

Cabina de fotos para eventos, publicada en https://facubooth.zerosolutions.cl (hosting cPanel de ZERO).

| Parte | Ruta | Para quién |
|---|---|---|
| Cabina (kiosko con cámara) | `/` | El iPad o equipo que queda en el evento |
| Panel del organizador | `/control` | El organizador: se empareja con la cabina y la controla (comandos, vista previa, música) |
| Panel de administración | `/admin` | El admin de la plataforma: eventos, dispositivos, sesiones y auditoría |
| Descarga de fotos | `/download/:id` | Los invitados (enlace o QR) |

## Estructura

- `server/`: lo que va en la carpeta `facubooth` del hosting. `index.php` atiende `/api/*` (`app/api.php`) y sirve la app
  React compilada (`spa/`). Copia `app/config.example.php` a `app/config.php` en el servidor; ese archivo, `app/storage/`
  y `media/` (fotos de los invitados) no van a git.
- `ios/`: genera las tres apps de iOS. Cada una es un contenedor Capacitor que abre su ruta de
  `facubooth.zerosolutions.cl`, así que los cambios publicados en el servidor llegan a las apps sin recompilarlas.

> El código fuente React original no estaba en el hosting; `server/spa/` es el build tal como estaba publicado.

## Apps de iOS (.ipa sin firmar)

El workflow `.github/workflows/ios-ipa.yml` compila en una Mac de GitHub Actions (`macos-15`) cada vez que cambia `ios/`
en `main`, o a mano desde *Actions → iOS IPA (unsigned) → Run workflow*. Las apps salen en el artefacto
`facubooth-ipa`:

- `Facubooth-cabina.ipa`: pantalla completa, sin barra de estado, con permiso de cámara.
- `Facubooth-organizador.ipa`
- `Facubooth-admin.ipa`

También se compilan en [Codemagic](https://codemagic.io) con `codemagic.yaml` (workflow *Facubooth iOS (unsigned)*,
Mac mini M2 del plan gratis): agrega este repo como app en Codemagic y cada push a `main` genera los tres .ipa como
artefactos del build.

Los .ipa **no están firmados**. Para instalarlos en un iPhone o iPad, fírmalos con tu Apple ID en
[Sideloadly](https://sideloadly.io) o [AltStore](https://altstore.io). Con un Apple ID gratis duran 7 días y se pueden
tener hasta 3 apps instaladas a la vez; con una cuenta de Apple Developer duran un año.

Para cambiar nombres, ids o rutas edita `ios/apps.tsv`. Para apuntar a otro servidor usa `FACUBOOTH_HOST`.
