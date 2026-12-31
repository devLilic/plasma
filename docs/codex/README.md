# Documentația Codex a proiectului Plasma

- [Activarea proiectului în LB-Portal](lb-portal-mos-play.md#activarea-proiectului-în-lb-portal) încarcă ediția selectată înainte de activare.

- [Suspendarea în OnAir LB-Portal](lb-portal-mos-play.md#suspendarea-în-onair-lb-portal) descrie marcajul local pentru elementele MOS suspendate.

- [Identitatea comună MOS](lb-portal-mos-play.md#identitatea-comună-playresume) separă elementele identice din știri diferite prin ID-urile transmise la PLAY/RESUME.
- [Sincronizarea bidirecțională](lb-portal-mos-play.md#sincronizare-bidirecțională-a-redării) actualizează marcajele Plasma și după PLAY/STOP din LB-Portal.

Acest director descrie comportamente și decizii de proiect care trebuie păstrate la modificări ulterioare. Înainte să schimbi o zonă documentată, citește pagina aferentă și instrucțiunile din [AGENTS.md](../../AGENTS.md).

## Documente

- [Plasma → LB-Portal](lb-portal-mos-play.md): secvența editorială MOS, marcajele VOX și fragmentele de vorbire pentru OnAir.

- [Notificări de eroare](error-notifications.md) — erori operaționale și validări afișate ca blocuri temporare în colțul din dreapta jos.

- [Pornirea frontendului în dezvoltare](frontend-development.md) — diagnosticarea scanării lente Vite, dependențele optimizate explicit și măsurătorile cu cache gol/păstrat.

- [PLAY MOS către LB-Portal](lb-portal-mos-play.md) — [configurarea proiectelor și conexiunilor](lb-portal-mos-play.md#configurare-și-securitate), PLAY și RESUME în LIVE, grafici succesive din aceeași secțiune și starea verde confirmate prin rezultatul LiveBoard în răspunsul HTTP, template-uri fără text, IP/port/cheie și payloadul HTTP (`params` opțional; RESUME folosește numai numele template-ului și nu cere parametri mapați). Include editorul de mapări, inclusiv maparea unui parametru sursă către mai multe câmpuri destinație și ignorarea parametrilor sursă fără destinație, execuția în simulare sau TCP LBC conectat manual, două grupuri complete A/B, pauzele de propagare și RESUME → PLAY, ieșirea manuală/automată, jurnalul comenzilor și recuperarea, inclusiv resincronizare locală offline și rapoarte explicite pentru execuțiile blocate. Acțiunea locală Stop all din OnAir oprește toate destinațiile configurate ale proiectului activ prin comenzi LBC și nu declanșează restaurările `after-stop`; nu schimbă ingress-ul HTTP Plasma. Salvările restricționate de starea graficii au mesaje localizate și păstrează draftul, fără excepții IPC pentru aceste cazuri așteptate. Documentele LB-Portal explică protocolul, sursele și receiverul TCP simulat; confirmarea TCP rămâne distinctă de output-ul video real.

  Playlisturile ENPS pot fi asociate explicit cu un proiect LB-Portal și sincronizate ca snapshoturi MOS pentru Beta-urile OnAir; recepția nu execută PLAY și nu schimbă proiectul activ. Contractul este documentat mai jos în aceeași pagină.

- Integrarea locală OnAir din LB-Portal citește CSV-urile PA la cerere și oferă PLAY/RESUME explicit per element mapat prin controllerul LiveBoard existent. Mapările per tip/template leagă câmpurile CSV de template-urile și câmpurile LiveBoard, cu mod de ieșire manual sau după durată configurat separat de Telejurnal/MOS. Acțiunile nu folosesc ingress-ul HTTP Plasma și nu modifică envelope-ul ori contractul de autentificare; detalii în [contractul PLAY](lb-portal-mos-play.md#scopul-etapei-curente) și [documentația OnAir](C:/Projects/LB-Portal/docs/CODEX_ONAIR_CSV.md).

- LB-Portal poate citi și `{prefix}wait_titles_locations.csv` ca o singură grafică OnAir cu câmpurile `Titlu`, `Locatie` și un singur `Template`. Este o extensie locală CSV și nu modifică bridge-ul HTTP Plasma; detalii în documentația OnAir indicată mai sus.

- Lista lungă de titluri OnAir LB-Portal păstrează ultimul card complet vizibil la capătul scrollului, în spațiul de deasupra barei fixe; detalii în contractul OnAir din LB-Portal.

- [Playlist Pregătire / LIVE](playlist-live.md) — titlu în sidebar, selectorul de regim lângă Refresh playlist în header, drawer-ul playlistului LIVE pe ecrane de maximum 767px cu burger înaintea taburilor, overlay blurat pe întreg viewportul și layout mobil fără spațiu rezervat înaintea Plasma, inserare prin „+” înaintea primului material, preview-ul intro oprit la primul marker OFF standalone inclusiv când apare inline, trei contexte independente, ecran pe lățimea disponibilă, ordonarea sincroanelor după text, inclusiv aparițiile repetate, primul titlu păstrat și afișat înaintea separatorului chiar fără potrivire în text sau când o valoare apare în VOX, separatorul elementelor neidentificate și drag & drop salvat per articol, Refresh MOS limitat la articolul curent și navigare tehnică Prev/Next, comenzile MOS prin LB-Portal HTTP și transportul TCP LBControl către LiveBoard, corecții locale MOS și contractele de verificare. Include submeniul Playlisturi pentru playlisturile create azi, filtrat după fusul orar configurat și ascuns pe pagina singurului playlist al zilei. Acest flux operațional înlocuiește prezentarea cu text integral pe pagina playlistului; datele originale rămân păstrate.

  Numele template-ului MOS apare la hover în colțul cardului, fără o coloană permanentă, și rămâne mânerul de reordonare.

- [Aparițiile MOS/VOX în text](enps-playlist-import.md#aparițiile-mos-și-vox-în-text) — identificare în script, inclusiv STAND UP și nume–funcție fără marcaj SINCRON, template-uri de persoane configurabile în Setări (`02_Nume` implicit) cu potrivire pe nume și suprapunere parțială de minimum 50% pentru funcția/afilierea compusă, sincroane în ordinea textuală, urmate de gruparea VOX între intervenții, titluri identice afișate o singură dată, maximum șapte cuvinte după curățarea TITRE/timecode-urilor și metadatelor tehnice de început, inclusiv `Video nr.` împreună cu numărul său; cifrele rostite se păstrează. Include prima replică și gruparea VOX-urilor dintre grafice, afișate numai ca blocuri galbene fără carduri MOS asociate, inclusiv pentru template-uri cu prefix numeric; lista completată cu graficele lipsă în ordinea ELEMENTE MOS, fără declarații inventate; textul integral în stânga și lista în dreapta.

- [Importul playlisturilor ENPS în Plasma](enps-playlist-import.md) — integrarea ENPS read-only, import HTM, catalogul modal filtrat după titlurile configurate, catalogul zilnic încărcat după autentificare fără citirea conținutului, importul programat zilnic cu catch-up la pornire, loturi secvențiale și limitare a ritmului cererilor, programul emisiunilor pe zile, blocul Astăzi cu evitare de refresh-uri repetate în fereastra de 5 minute, două încercări automate de reconectare la sesiune expirată, BasicContent inclusiv pentru INTRO adresabil, cu INTRO păstrat în snapshot și exclus din lista de elemente pentru MOS, parserul/adaptorul, excluderile, refresh-ul și contractele de securitate.

- [Selecția ediției OnAir](lb-portal-mos-play.md#sincronizarea-playlisturilor-enps-pentru-onair) folosește un singur catalog ENPS/local pe intervalul de cinci zile (ultimele trei zile, azi și mâine), preselectează ediția disponibilă următoare în fusul Chișinău și cere confirmare înaintea încărcării istorice; snapshoturile nu opresc grafica LiveBoard.

## Regula de întreținere

Consola LB-Portal păstrează până la 100 de cereri recente în memoria procesului, afișează ultimele 50 și formatează corpul JSON doar la deschiderea detaliilor; acestea sunt limite de afișare/performance, fără modificări ale payloadului Plasma.

Corecția [PLAY OnAir pentru câmpuri compuse](lb-portal-mos-play.md#scopul-etapei-curente) păstrează numele și funcția unite cu separatorul configurat în toate destinațiile (`Nume` și `Nume_M`), inclusiv la verificarea Resume. Afectează adaptorul local LB-Portal și păstrează contractul HTTP Plasma.

Zona OnAir din LB-Portal consultă exporturile CSV PA prin Refresh manual și folder configurat per proiect. Selectorul unic din OnAir alege proiectul CSV și proiectul de activare; activarea rămâne explicită, iar simpla selecție nu schimbă runtime-ul și nu trimite comenzi LiveBoard. Contractul HTTP Plasma rămâne neschimbat; delimitarea este consemnată în [contractul PLAY](lb-portal-mos-play.md#scopul-etapei-curente) și în `C:\Projects\LB-Portal\docs\CODEX_ONAIR_CSV.md`.

OnAir afișează știrile Plasma într-un panou vertical. Proiectele CSV păstrează alegerea folderului.

Mapările CSV OnAir se configurează separat de sursele MOS, după tipul graficii și template-ul primit din export, și pregătesc valori pentru targeturile LiveBoard existente. O valoare destinație poate compune două câmpuri sursă cu separator configurabil; contractul notează comportamentul valorilor goale și faptul că payloadul Plasma rămâne neschimbat. Previziunea datelor și taburile Invitați/Beta nu activează proiecte și nu schimbă payloadul sau comenzile Plasma.

Interfața OnAir aliniază supratitlul și titlul lângă numărul original CSV și oferă Refresh CSV într-o bară fixă în stânga pentru liste lungi; operația de import și contractul Plasma rămân cele documentate.

Pentru locații și intervenții telefonice fără template în CSV, LB-Portal permite template-uri implicite per proiect; un template nevid din export are prioritate. Detaliile și verificările sunt în documentul OnAir din LB-Portal.

Verificarea extinderii OnAir: 141 teste relevante LB-Portal, 45 verificări Electron izolate, QA renderer și build NSIS trecute; limitările suitei generale și ale capturilor native sunt consemnate separat în documentul OnAir. Codul Plasma nu a fost modificat.

[Durata automată MOS](lb-portal-mos-play.md#durata-automată-și-revenirea-mos-la-starea-implicită) este transmisă de LB-Portal prin `automaticDurationSeconds` și `remainingDurationMs`. Plasma revine local din verde/Resume la implicit/Play la expirare, cu temporizatoare per secțiune și păstrarea timpului rămas la PLAY identic. Actualizarea este aditivă și se livrează întâi în LB-Portal, apoi în Plasma.

Verificarea duratei automate, 19 octombrie 2026: **75 teste LB-Portal, 25 teste frontend Plasma și ambele build-uri de producție — PASS**, inclusiv installer NSIS actualizat. Probele folosesc receiverul/controllerul și TCP mock, plus temporizatoare frontend controlate, fără instalație LiveBoard reală.

[Contractul PLAY](lb-portal-mos-play.md#proiecte-în-lb-portal) include interacțiunile configurabile între secțiuni în LB-Portal: suspendare/revenire legată de durata existentă, reguli per proiect și jurnal, reguli reciproce independente când acțiunile lor nu declanșează alte reguli, fără modificarea cererii HTTP Plasma. Contractul detaliat este `C:\Projects\LB-Portal\docs\CODEX_SECTION_INTERACTIONS.md`.

Verificarea etapei de interacțiuni: **90 teste LB-Portal, 12 teste Plasma, 159 verificări Electron și build NSIS — PASS**, cu setări temporare și TCP mock. Editorul la 640/1280/1920 px și consola au fost verificate separat în rendererul compilat, cu șapte capturi revizuite și fără deplasare orizontală. Documentația detaliază instrumentele, pornirea maximizată fără DevTools și verificările rămase pentru instalația LiveBoard reală.

Potrivirea [aparițiilor MOS din text](enps-playlist-import.md#aparițiile-mos-și-vox-în-text) alocă o singură comandă fiecărei intervenții, cu prioritate pentru numele exacte și prefix diplomatic `E.S.` opțional. Comenzile nelocalizate rămân toate la sfârșitul listei, fără fragmente inventate; frontendul respectă timeline-ul și păstrează template-urile fără text.

Organizarea secțiunilor LB-Portal în proiecte este descrisă în [contractul PLAY](lb-portal-mos-play.md#proiecte-în-lb-portal): instalare nouă fără proiecte incluse, proiecte create de operator, mod CSV sau `plasma.test`, ștergere completă, import/export JSON cu identificatori noi, blocarea execuției fără proiect activ sau pentru proiectele CSV și păstrarea contextului istoric. Fila editorului „Mapări CSV OnAir” este disponibilă numai pentru proiectele în modul CSV. Contractul HTTP nu s-a schimbat. Documentul detaliat LB-Portal este `C:\Projects\LB-Portal\docs\CODEX_MOS_PROJECTS.md`.

Editorul LB-Portal permite reordonarea salvată a secțiunilor și duplicarea proiectelor în copii independente cu nume editabil, mapări și reguli refăcute pe identificatori noi. Salvarea exclusivă a ordinii păstrează runtime-ul activ; duplicarea nu schimbă proiectul activ.

Proiectele LB-Portal pot conține și grafici fixe configurate opțional (de exemplu logo sau burtieră cu date constante). Acestea se lansează local din OnAir prin controllerul LiveBoard; banda de jos este vizibilă pentru toate proiectele și păstrează Stop all când nu există grafică fixă. Butonul oprește destinațiile tuturor secțiunilor proiectului activ, fără restaurări automate. Funcțiile nu vin din Plasma și nu modifică payloadul PLAY ori receiverul. Detaliile sunt în `C:\Projects\LB-Portal\docs\CODEX_MOS_PROJECTS.md` și `CODEX_LIVEBOARD_EXECUTION.md`.

Extensia editorului din 19 octombrie 2026: 44 teste LB-Portal, verificarea fluxurilor noi/layoutului în renderer și build-ul NSIS au trecut. Limitarea probei Electron generale la afișarea pașilor din raport este documentată separat în contractul proiectelor LB-Portal.

Verificarea etapei de proiecte: 68 teste LB-Portal, 11 teste Plasma, 110 verificări Electron și build NSIS — toate trecute, cu setări temporare și receiver TCP mock.

Documentația și testele sunt parte din contractul funcțional, nu sunt note opționale. Dacă o modificare autorizată schimbă comportamentul descris, actualizează documentul în aceeași schimbare și ajustează testele relevante. Nu șterge o regulă doar pentru că pare redundantă înainte de a verifica traseul complet frontend–backend–persistență.

[Importul ENPS](enps-playlist-import.md#contractul-enps-și-adaptorul) tratează segmentele personalizate, precum `No comment`, ca `BETA` în story-ul corespunzător.

[Blocul Astăzi](enps-playlist-import.md) permite reimportul edițiilor șterse și revalidează referințele locale.

[Afișarea textului sursă în LIVE](enps-playlist-import.md#text-sursă-la-cerere-în-live) folosește snapshotul ENPS și marcajele MOS, la cerere.
În LIVE, cardurile MOS confirmate ON AIR se fixează la marginea zonei de derulare până la retragere sau expirare. Detaliile sunt în [Playlist Pregătire / LIVE](playlist-live.md).
Sincronizarea efectelor regulilor MOS între secțiuni și revenirea graficii suspendate sunt documentate în [contractul Plasma → LB-Portal](lb-portal-mos-play.md#sincronizarea-stărilor-între-secțiuni).
