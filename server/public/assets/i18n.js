'use strict';
// Texte der Verwaltung. Der deutsche Text im Code ist zugleich der Schlüssel: [Türkisch, Englisch, Arabisch].
const TEXTS = {
  // Anmeldung und Allgemeines
  'Verwaltung': ['Yönetim', 'Administration', 'الإدارة'],
  'Moscheen, Benutzer und Geräte': ['Camiler, kullanıcılar ve cihazlar', 'Mosques, users and devices', 'المساجد والمستخدمون والأجهزة'],
  'Anzeige bearbeiten': ['Ekranı düzenle', 'Edit display', 'تعديل الشاشة'],
  'Texte und Bilder deiner Moschee': ['Caminizin metinleri ve resimleri', 'Texts and images of your mosque', 'نصوص وصور مسجدك'],
  'Farben anpassen': ['Renkleri değiştir', 'Change colours', 'تغيير الألوان'],
  'Farben der Anzeige deiner Moschee': ['Caminizin ekran renkleri', 'Display colours of your mosque', 'ألوان شاشة مسجدك'],
  'Bereiche': ['Bölümler', 'Sections', 'الأقسام'],
  'Sprache': ['Dil', 'Language', 'اللغة'],
  'Abmelden': ['Çıkış', 'Sign out', 'خروج'],
  'Anmelden': ['Giriş yap', 'Sign in', 'تسجيل الدخول'],
  'E-Mail': ['E-posta', 'Email', 'البريد الإلكتروني'],
  'Passwort': ['Şifre', 'Password', 'كلمة المرور'],
  'Passwort anzeigen': ['Şifreyi göster', 'Show password', 'إظهار كلمة المرور'],
  'Speichern': ['Kaydet', 'Save', 'حفظ'],
  'Gespeichert': ['Kaydedildi', 'Saved', 'تم الحفظ'],
  'Gespeichert. Gleich auf dem Display zu sehen.': ['Kaydedildi. Birazdan ekranda görünecek.', 'Saved. It will appear on the display shortly.', 'تم الحفظ. سيظهر على الشاشة بعد قليل.'],
  'Änderungen verwerfen?': ['Değişiklikler silinsin mi?', 'Discard changes?', 'هل تريد تجاهل التغييرات؟'],
  'Zurück': ['Geri', 'Back', 'رجوع'],
  'Erneut laden': ['Yeniden yükle', 'Reload', 'إعادة التحميل'],
  'Hinzufügen': ['Ekle', 'Add', 'إضافة'],
  'Name': ['Ad', 'Name', 'الاسم'],
  'Mein Passwort ändern': ['Şifremi değiştir', 'Change my password', 'تغيير كلمة المرور'],
  'Bisheriges Passwort': ['Mevcut şifre', 'Current password', 'كلمة المرور الحالية'],
  'Neues Passwort': ['Yeni şifre', 'New password', 'كلمة المرور الجديدة'],
  'Mindestens 8 Zeichen. Auf anderen Geräten wirst du abgemeldet.': ['En az 8 karakter. Diğer cihazlardaki oturumlarınız kapatılır.', 'At least 8 characters. You will be signed out on other devices.', '8 أحرف على الأقل. سيتم تسجيل خروجك من الأجهزة الأخرى.'],
  'Passwort ändern': ['Şifreyi değiştir', 'Change password', 'تغيير كلمة المرور'],
  'Passwort geändert': ['Şifre değiştirildi', 'Password changed', 'تم تغيير كلمة المرور'],
  'Keine Verbindung zum Server.': ['Sunucuya bağlanılamıyor.', 'No connection to the server.', 'لا يوجد اتصال بالخادم.'],
  'Deine Anmeldung ist abgelaufen. Bitte melde dich neu an.': ['Oturumunuzun süresi doldu. Lütfen tekrar giriş yapın.', 'Your session has expired. Please sign in again.', 'انتهت الجلسة. يرجى تسجيل الدخول من جديد.'],
  'Dafür fehlt dir die Berechtigung.': ['Bunun için yetkiniz yok.', 'You do not have permission for this.', 'ليس لديك صلاحية لهذا.'],
  'Das hat nicht geklappt (Fehler {0}).': ['İşlem başarısız oldu (hata {0}).', 'That did not work (error {0}).', 'لم تنجح العملية (خطأ {0}).'],

  // Panel: Texte
  'Texte': ['Metinler', 'Texts', 'النصوص'],
  'Bilder': ['Resimler', 'Images', 'الصور'],
  'Aussehen': ['Görünüm', 'Appearance', 'المظهر'],
  'Moschee': ['Cami', 'Mosque', 'المسجد'],
  'Dir ist noch keine Moschee zugewiesen. Bitte wende dich an den Super-Admin.': ['Size henüz bir cami atanmamış. Lütfen süper yöneticiye başvurun.', 'No mosque has been assigned to you yet. Please contact the super admin.', 'لم يتم تعيين مسجد لك بعد. يرجى التواصل مع المدير العام.'],
  'Ankündigung': ['Duyuru', 'Announcement', 'الإعلان'],
  'Zum Beispiel: Freitagsgebet 13:30 Uhr': ['Örnek: Cuma namazı 13:30', 'For example: Friday prayer 13:30', 'مثال: صلاة الجمعة 13:30'],
  'Steht rechts neben den Gebetszeiten.': ['Namaz vakitlerinin sağında görünür.', 'Shown to the right of the prayer times.', 'يظهر على يمين مواقيت الصلاة.'],
  'Ankündigung anzeigen': ['Duyuruyu göster', 'Show announcement', 'إظهار الإعلان'],
  'Lauftext': ['Kayan yazı', 'Scrolling text', 'الشريط المتحرك'],
  'Läuft unten durch das Bild.': ['Ekranın altından geçer.', 'Runs along the bottom of the screen.', 'يمر في أسفل الشاشة.'],
  'Name der Moschee': ['Caminin adı', 'Name of the mosque', 'اسم المسجد'],
  'Obere Zeile': ['Üst satır', 'Top line', 'السطر العلوي'],
  'Untere Zeile': ['Alt satır', 'Bottom line', 'السطر السفلي'],
  'Farben': ['Renkler', 'Colours', 'الألوان'],

  // Panel: Bilder
  'Ein eingeschaltetes Bild füllt den ganzen Bildschirm, zum Beispiel für Cenaze oder Mevlüt.': ['Açık olan resim tüm ekranı kaplar, örneğin cenaze veya mevlit için.', 'An image that is switched on fills the whole screen, for example for a funeral or an event.', 'الصورة المفعّلة تملأ الشاشة كاملة، مثلاً لجنازة أو مناسبة.'],
  'Das Display zeigt gerade ein Bild statt der Gebetszeiten.': ['Ekranda şu an namaz vakitleri yerine bir resim gösteriliyor.', 'The display is currently showing an image instead of the prayer times.', 'تعرض الشاشة الآن صورة بدلاً من مواقيت الصلاة.'],
  'Das Display zeigt gerade {0} Bilder im Wechsel statt der Gebetszeiten.': ['Ekranda şu an namaz vakitleri yerine sırayla {0} resim gösteriliyor.', 'The display is currently rotating {0} images instead of the prayer times.', 'تتناوب على الشاشة الآن صور عددها {0} بدلاً من مواقيت الصلاة.'],
  'Nach jedem Bild erscheinen die Gebetszeiten.': ['Her resimden sonra namaz vakitleri gösterilir.', 'The prayer times appear after every image.', 'تظهر مواقيت الصلاة بعد كل صورة.'],
  'Bild hochladen': ['Resim yükle', 'Upload image', 'رفع صورة'],
  'Wird hochgeladen …': ['Yükleniyor …', 'Uploading …', 'جارٍ الرفع …'],
  'Hochgeladen. Jetzt „Anzeigen“ einschalten.': ['Yüklendi. Şimdi “Göster”i açın.', 'Uploaded. Now switch on “Show”.', 'تم الرفع. فعّل الآن «إظهار».'],
  'Hochgeladenes Bild': ['Yüklenen resim', 'Uploaded image', 'الصورة المرفوعة'],
  'Anzeigen': ['Göster', 'Show', 'إظهار'],
  'Gleich auf dem Display zu sehen.': ['Birazdan ekranda görünecek.', 'It will appear on the display shortly.', 'سيظهر على الشاشة بعد قليل.'],
  'Wird gleich ausgeblendet.': ['Birazdan ekrandan kalkacak.', 'It will disappear from the display shortly.', 'سيختفي من الشاشة بعد قليل.'],
  'Wie lange?': ['Ne kadar süre?', 'How long?', 'إلى متى؟'],
  'Bis {0} Uhr': ['Bitiş: {0}', 'Until {0}', 'حتى {0}'],
  'Bis ich es ausschalte': ['Ben kapatana kadar', 'Until I switch it off', 'حتى أوقفها بنفسي'],
  'Noch 2 Stunden': ['2 saat daha', 'For 2 more hours', 'لمدة ساعتين'],
  'Bis heute Abend': ['Bu gece yarısına kadar', 'Until tonight', 'حتى نهاية اليوم'],
  'Bis morgen Abend': ['Yarın gece yarısına kadar', 'Until tomorrow night', 'حتى نهاية الغد'],
  'Andere Zeit …': ['Başka zaman …', 'Other time …', 'وقت آخر …'],
  'Ausblenden am': ['Kaldırılma zamanı', 'Hide on', 'وقت الإخفاء'],
  'Zeit übernehmen': ['Zamanı kaydet', 'Set time', 'اعتماد الوقت'],
  'Bitte Datum und Uhrzeit wählen.': ['Lütfen tarih ve saat seçin.', 'Please choose a date and time.', 'يرجى اختيار التاريخ والوقت.'],
  'Übernommen': ['Kaydedildi', 'Done', 'تم'],
  'Löschen': ['Sil', 'Delete', 'حذف'],
  'Dieses Bild löschen?': ['Bu resim silinsin mi?', 'Delete this image?', 'هل تريد حذف هذه الصورة؟'],
  'Bild gelöscht': ['Resim silindi', 'Image deleted', 'تم حذف الصورة'],
  'Gebetszeiten nach jedem Bild zeigen': ['Her resimden sonra namaz vakitlerini göster', 'Show prayer times after every image', 'إظهار مواقيت الصلاة بعد كل صورة'],
  'Diese Datei lässt sich nicht als Bild öffnen. Bitte JPG oder PNG verwenden, bei einem PDF einen Screenshot machen.': ['Bu dosya resim olarak açılamıyor. Lütfen JPG veya PNG kullanın, PDF için ekran görüntüsü alın.', 'This file cannot be opened as an image. Please use JPG or PNG. For a PDF, take a screenshot.', 'لا يمكن فتح هذا الملف كصورة. استخدم JPG أو PNG، وخذ لقطة شاشة لملفات PDF.'],
  'Das Bild lässt sich nicht klein genug speichern.': ['Resim yeterince küçültülemiyor.', 'The image cannot be made small enough.', 'لا يمكن تصغير الصورة بما يكفي.'],

  // Farben
  'Es ist keine Moschee ausgewählt.': ['Cami seçilmedi.', 'No mosque is selected.', 'لم يتم اختيار مسجد.'],
  'Hintergrund': ['Arka plan', 'Background', 'الخلفية'],
  'Grundfarbe': ['Ana renk', 'Base colour', 'اللون الأساسي'],
  'Verlauf': ['Renk geçişi', 'Gradient', 'التدرج'],
  'Lichtschein oben': ['Üst ışıltı', 'Glow at top', 'التوهج العلوي'],
  'Lichtschein unten': ['Alt ışıltı', 'Glow at bottom', 'التوهج السفلي'],
  'Schrift': ['Yazı', 'Text', 'الخط'],
  'Hauptschrift': ['Ana yazı', 'Main text', 'النص الرئيسي'],
  'Nebenschrift': ['İkincil yazı', 'Secondary text', 'النص الثانوي'],
  'Wetterbeschreibung': ['Hava durumu açıklaması', 'Weather description', 'وصف الطقس'],
  'Gebetszeiten': ['Namaz vakitleri', 'Prayer times', 'مواقيت الصلاة'],
  'Karte oben': ['Kartın üstü', 'Card top', 'أعلى البطاقة'],
  'Karte unten': ['Kartın altı', 'Card bottom', 'أسفل البطاقة'],
  'Countdown': ['Geri sayım', 'Countdown', 'العد التنازلي'],
  'Felder und Rahmen': ['Alanlar ve çerçeveler', 'Panels and borders', 'اللوحات والإطارات'],
  'Feldfläche': ['Alan rengi', 'Panel colour', 'لون اللوحة'],
  'Rahmen': ['Çerçeve', 'Border', 'الإطار'],
  'Rahmenleuchten': ['Çerçeve ışıltısı', 'Border glow', 'توهج الإطار'],
  'Links': ['Sol', 'Left', 'يسار'],
  'Mitte': ['Orta', 'Middle', 'وسط'],
  'Rechts': ['Sağ', 'Right', 'يمين'],
  'Weitere Akzente': ['Diğer vurgular', 'Other accents', 'ألوان إضافية'],
  'Farben kopieren oder einfügen': ['Renkleri kopyala veya yapıştır', 'Copy or paste colours', 'نسخ الألوان أو لصقها'],
  'Farbcode': ['Renk kodu', 'Colour code', 'رمز الألوان'],
  'Kopiere den Text, um die Farben in eine andere Moschee zu übernehmen.': ['Renkleri başka bir camiye aktarmak için metni kopyalayın.', 'Copy this text to use the colours for another mosque.', 'انسخ هذا النص لاستخدام الألوان في مسجد آخر.'],
  'Farbcode anwenden': ['Renk kodunu uygula', 'Apply colour code', 'تطبيق رمز الألوان'],
  'Das ist kein gültiger Farbcode.': ['Bu geçerli bir renk kodu değil.', 'This is not a valid colour code.', 'رمز الألوان غير صالح.'],
  'Übernommen. Zum Anzeigen auf dem Display noch speichern.': ['Uygulandı. Ekranda görünmesi için kaydedin.', 'Applied. Save to show it on the display.', 'تم التطبيق. احفظ ليظهر على الشاشة.'],
  'Standardfarben wiederherstellen': ['Varsayılan renklere dön', 'Restore default colours', 'استعادة الألوان الافتراضية'],
  'Eigene Farben löschen und die Standardfarben anzeigen?': ['Kendi renkleriniz silinip varsayılan renkler gösterilsin mi?', 'Delete your own colours and use the default colours?', 'هل تريد حذف ألوانك واستخدام الألوان الافتراضية؟'],
  'Standardfarben wiederhergestellt': ['Varsayılan renkler geri yüklendi', 'Default colours restored', 'تمت استعادة الألوان الافتراضية'],

  // Verwaltung: Moscheen
  'Moscheen': ['Camiler', 'Mosques', 'المساجد'],
  'Neue Moschee': ['Yeni cami', 'New mosque', 'مسجد جديد'],
  'Ausgeschaltet': ['Kapalı', 'Switched off', 'متوقف'],
  'Noch keine Moschee angelegt.': ['Henüz cami eklenmedi.', 'No mosque has been added yet.', 'لم تتم إضافة أي مسجد بعد.'],
  'Diese Moschee gibt es nicht mehr.': ['Bu cami artık mevcut değil.', 'This mosque no longer exists.', 'هذا المسجد لم يعد موجودًا.'],
  'Texte und Bilder bearbeiten': ['Metinleri ve resimleri düzenle', 'Edit texts and images', 'تعديل النصوص والصور'],
  'Standort und Wetter': ['Konum ve hava durumu', 'Location and weather', 'الموقع والطقس'],
  'Diyanet-Orts-ID': ['Diyanet ilçe kodu', 'Diyanet location ID', 'رقم الموقع في ديانت'],
  '11007 ist Duisburg': ['11007 Duisburg’dur', '11007 is Duisburg', '11007 هو دويسبورغ'],
  'Wetter-Ort': ['Hava durumu yeri', 'Weather location', 'موقع الطقس'],
  'Eigener OpenWeather-Key': ['Özel OpenWeather anahtarı', 'Own OpenWeather key', 'مفتاح OpenWeather خاص'],
  'Ein Key ist gespeichert. Leer lassen, um ihn zu behalten.': ['Kayıtlı bir anahtar var. Korumak için boş bırakın.', 'A key is stored. Leave empty to keep it.', 'يوجد مفتاح محفوظ. اتركه فارغًا للاحتفاظ به.'],
  'Ohne Eintrag gilt der Key des Servers.': ['Boş bırakılırsa sunucunun anahtarı kullanılır.', 'If empty, the server key is used.', 'إذا تُرك فارغًا يُستخدم مفتاح الخادم.'],
  'Gespeicherten Key löschen': ['Kayıtlı anahtarı sil', 'Delete stored key', 'حذف المفتاح المحفوظ'],
  'Kennung (Client-ID)': ['Kimlik (Client ID)', 'Identifier (client ID)', 'المعرّف (Client ID)'],
  'Leer lassen, um sie aus dem Namen zu bilden.': ['Addan oluşturulması için boş bırakın.', 'Leave empty to create it from the name.', 'اتركه فارغًا ليُنشأ من الاسم.'],
  'Steht auch auf dem Raspberry Pi. Eine Änderung trennt die Displays, bis sie dort angepasst ist.': ['Raspberry Pi üzerinde de kayıtlıdır. Değiştirirseniz orada da güncellenene kadar ekranların bağlantısı kesilir.', 'Also stored on the Raspberry Pi. Changing it disconnects the displays until it is updated there.', 'محفوظ أيضًا على Raspberry Pi. تغييره يفصل الشاشات حتى يتم تحديثه هناك.'],
  'Display eingeschaltet': ['Ekran açık', 'Display switched on', 'الشاشة مفعّلة'],
  'Moschee löschen': ['Camiyi sil', 'Delete mosque', 'حذف المسجد'],
  '„{0}“ mit allen Texten, Bildern und Farben löschen?': ['“{0}” tüm metinleri, resimleri ve renkleriyle silinsin mi?', 'Delete “{0}” with all texts, images and colours?', 'هل تريد حذف «{0}» مع جميع النصوص والصور والألوان؟'],
  'Moschee gelöscht': ['Cami silindi', 'Mosque deleted', 'تم حذف المسجد'],

  // Verwaltung: Benutzer
  'Benutzer': ['Kullanıcılar', 'Users', 'المستخدمون'],
  'Neuer Benutzer': ['Yeni kullanıcı', 'New user', 'مستخدم جديد'],
  'Verwalter': ['Yönetici', 'Manager', 'مشرف'],
  'Super-Admin': ['Süper yönetici', 'Super admin', 'مدير عام'],
  'Alle Moscheen': ['Tüm camiler', 'All mosques', 'جميع المساجد'],
  'Keine Moschee zugewiesen': ['Cami atanmadı', 'No mosque assigned', 'لا يوجد مسجد معيّن'],
  'Gesperrt': ['Engelli', 'Blocked', 'محظور'],
  'Noch keine Benutzer.': ['Henüz kullanıcı yok.', 'No users yet.', 'لا يوجد مستخدمون بعد.'],
  'Diesen Benutzer gibt es nicht mehr.': ['Bu kullanıcı artık mevcut değil.', 'This user no longer exists.', 'هذا المستخدم لم يعد موجودًا.'],
  'Zugang': ['Erişim', 'Access', 'الوصول'],
  'Mindestens 8 Zeichen': ['En az 8 karakter', 'At least 8 characters', '8 أحرف على الأقل'],
  'Leer lassen, um es zu behalten. Ein neues Passwort meldet den Benutzer überall ab.': ['Korumak için boş bırakın. Yeni şifre, kullanıcının tüm oturumlarını kapatır.', 'Leave empty to keep it. A new password signs the user out everywhere.', 'اتركه فارغًا للاحتفاظ بها. كلمة المرور الجديدة تسجّل خروج المستخدم من كل الأجهزة.'],
  'Rolle': ['Rol', 'Role', 'الدور'],
  'Verwalter, nur zugewiesene Moscheen': ['Yönetici, yalnızca atanan camiler', 'Manager, assigned mosques only', 'مشرف، المساجد المعيّنة فقط'],
  'Super-Admin, darf alles': ['Süper yönetici, tam yetki', 'Super admin, full access', 'مدير عام، كل الصلاحيات'],
  'Zugang aktiv': ['Erişim açık', 'Access enabled', 'الوصول مفعّل'],
  'Lege zuerst eine Moschee an.': ['Önce bir cami ekleyin.', 'Add a mosque first.', 'أضف مسجدًا أولًا.'],
  'Benutzer löschen': ['Kullanıcıyı sil', 'Delete user', 'حذف المستخدم'],
  '{0} löschen?': ['{0} silinsin mi?', 'Delete {0}?', 'هل تريد حذف {0}؟'],
  'Benutzer gelöscht': ['Kullanıcı silindi', 'User deleted', 'تم حذف المستخدم'],

  // Verwaltung: Geräte
  'Geräte': ['Cihazlar', 'Devices', 'الأجهزة'],
  'gerade eben': ['az önce', 'just now', 'الآن'],
  'Bestätigen': ['Onay bekliyor', 'Needs approval', 'بانتظار التأكيد'],
  'Kein Kontakt': ['Bağlantı yok', 'No contact', 'لا يوجد اتصال'],
  'Update geplant': ['Güncelleme planlandı', 'Update scheduled', 'التحديث مجدول'],
  'Update fehlgeschlagen': ['Güncelleme başarısız', 'Update failed', 'فشل التحديث'],
  'Läuft': ['Çalışıyor', 'Running', 'يعمل'],
  '{0}, Version {1}': ['{0}, sürüm {1}', '{0}, version {1}', '{0}، الإصدار {1}'],
  'Noch kein Gerät. Ein Raspberry Pi meldet sich nach der Einrichtung von selbst.': ['Henüz cihaz yok. Raspberry Pi kurulumdan sonra kendiliğinden görünür.', 'No devices yet. A Raspberry Pi registers itself after setup.', 'لا توجد أجهزة بعد. يظهر Raspberry Pi تلقائيًا بعد الإعداد.'],
  'Neueste Version:': ['En yeni sürüm:', 'Latest version:', 'أحدث إصدار:'],
  'Noch keine signierte Version veröffentlicht.': ['Henüz imzalı bir sürüm yayımlanmadı.', 'No signed version has been published yet.', 'لم يُنشر أي إصدار موقّع بعد.'],
  'Teste sie zuerst auf einem Gerät. Tippe es dafür unten an.': ['Önce tek bir cihazda deneyin. Bunun için aşağıdan seçin.', 'Test it on one device first. Tap it below.', 'جرّبه على جهاز واحد أولًا. اختره من القائمة أدناه.'],
  'Auf einem Gerät heute Nacht installieren': ['Bu gece bir cihaza yükle', 'Install on one device tonight', 'التثبيت الليلة على جهاز واحد'],
  'Auf allen {0} Geräten heute Nacht installieren': ['Bu gece {0} cihazın hepsine yükle', 'Install on all {0} devices tonight', 'التثبيت الليلة على جميع الأجهزة ({0})'],
  'Version {0} heute Nacht installieren? Anzahl der Geräte: {1}': ['{0} sürümü bu gece yüklensin mi? Cihaz sayısı: {1}', 'Install version {0} tonight? Number of devices: {1}', 'هل تريد تثبيت الإصدار {0} الليلة؟ عدد الأجهزة: {1}'],
  'Update freigegeben': ['Güncelleme onaylandı', 'Update approved', 'تمت الموافقة على التحديث'],
  'Dieses Gerät gibt es nicht mehr.': ['Bu cihaz artık mevcut değil.', 'This device no longer exists.', 'هذا الجهاز لم يعد موجودًا.'],
  'Status': ['Durum', 'Status', 'الحالة'],
  'Version': ['Sürüm', 'Version', 'الإصدار'],
  'Kontakt': ['Son bağlantı', 'Last contact', 'آخر اتصال'],
  'Gerätecode': ['Cihaz kodu', 'Device code', 'رمز الجهاز'],
  'Vergleiche den Gerätecode mit dem auf dem Raspberry Pi. Erst danach nimmt das Gerät an Updates teil.': ['Cihaz kodunu Raspberry Pi üzerindekiyle karşılaştırın. Cihaz ancak onaydan sonra güncelleme alır.', 'Compare the device code with the one on the Raspberry Pi. The device only receives updates after that.', 'قارن رمز الجهاز بالرمز الظاهر على Raspberry Pi. لا يتلقى الجهاز التحديثات إلا بعد ذلك.'],
  'Gerät bestätigen': ['Cihazı onayla', 'Approve device', 'تأكيد الجهاز'],
  'Gerät bestätigt': ['Cihaz onaylandı', 'Device approved', 'تم تأكيد الجهاز'],
  'Version {0} wird beim nächsten Kontakt installiert, spätestens in etwa 10 Minuten.': ['{0} sürümü bir sonraki bağlantıda, en geç yaklaşık 10 dakika içinde yüklenecek.', 'Version {0} will be installed at the next contact, within about 10 minutes.', 'سيتم تثبيت الإصدار {0} عند الاتصال التالي، خلال 10 دقائق تقريبًا.'],
  'Version {0} wird heute Nacht zwischen 2 und 3 Uhr installiert.': ['{0} sürümü bu gece saat 2 ile 3 arasında yüklenecek.', 'Version {0} will be installed tonight between 2 and 3 am.', 'سيتم تثبيت الإصدار {0} الليلة بين الساعة 2 و3.'],
  'Jetzt installieren': ['Şimdi yükle', 'Install now', 'التثبيت الآن'],
  'Update startet gleich': ['Güncelleme birazdan başlayacak', 'Update will start shortly', 'سيبدأ التحديث بعد قليل'],
  'Update abbrechen': ['Güncellemeyi iptal et', 'Cancel update', 'إلغاء التحديث'],
  'Update abgebrochen': ['Güncelleme iptal edildi', 'Update cancelled', 'تم إلغاء التحديث'],
  '{0} heute Nacht installieren': ['{0} sürümünü bu gece yükle', 'Install {0} tonight', 'تثبيت {0} الليلة'],
  'Name speichern': ['Adı kaydet', 'Save name', 'حفظ الاسم'],
  'Gerät entfernen': ['Cihazı kaldır', 'Remove device', 'إزالة الجهاز'],
  '„{0}“ aus der Liste entfernen? Läuft es noch, meldet es sich erneut an.': ['“{0}” listeden kaldırılsın mı? Hâlâ çalışıyorsa yeniden görünür.', 'Remove “{0}” from the list? If it is still running, it will register again.', 'هل تريد إزالة «{0}» من القائمة؟ إذا كان لا يزال يعمل فسيظهر من جديد.'],
  'Gerät entfernt': ['Cihaz kaldırıldı', 'Device removed', 'تمت إزالة الجهاز'],

  // Weitere Farbnamen aus theme-runtime.js
  'Haupt-Hervorhebung': ['Ana vurgu', 'Main accent', 'اللون البارز'],
  'Weiche Hervorhebung': ['Yumuşak vurgu', 'Soft accent', 'لون بارز ناعم'],
  'Positive Hervorhebung': ['Olumlu vurgu', 'Positive accent', 'لون إيجابي'],
  'Positive Hervorhebung dunkel': ['Koyu olumlu vurgu', 'Dark positive accent', 'لون إيجابي داكن'],
  'Info-Hervorhebung': ['Bilgi vurgusu', 'Info accent', 'لون المعلومات'],
  'Sekundäre Hervorhebung': ['İkincil vurgu', 'Secondary accent', 'لون ثانوي'],
  'Sanftes Leuchten': ['Hafif ışıltı', 'Soft glow', 'توهج خفيف'],

  // Meldungen des Servers
  'E-Mail oder Passwort ist falsch.': ['E-posta veya şifre yanlış.', 'Email or password is incorrect.', 'البريد الإلكتروني أو كلمة المرور غير صحيحة.'],
  'Das bisherige Passwort ist falsch.': ['Mevcut şifre yanlış.', 'The current password is incorrect.', 'كلمة المرور الحالية غير صحيحة.'],
  'Gültige E-Mail erforderlich.': ['Geçerli bir e-posta gerekli.', 'A valid email is required.', 'يلزم بريد إلكتروني صالح.'],
  'Passwort mindestens 8 Zeichen.': ['Şifre en az 8 karakter olmalı.', 'The password needs at least 8 characters.', 'يجب ألا تقل كلمة المرور عن 8 أحرف.'],
  'E-Mail existiert bereits.': ['Bu e-posta zaten kayıtlı.', 'This email already exists.', 'هذا البريد الإلكتروني موجود بالفعل.'],
  'Der letzte aktive Super-Admin kann nicht entfernt oder herabgestuft werden.': ['Son etkin süper yönetici silinemez veya yetkisi düşürülemez.', 'The last active super admin cannot be removed or downgraded.', 'لا يمكن حذف آخر مدير عام نشط أو خفض صلاحياته.'],
  'Name ist erforderlich.': ['Ad gerekli.', 'A name is required.', 'الاسم مطلوب.'],
  'Location-ID muss positiv sein.': ['Konum kodu pozitif olmalı.', 'The location ID must be positive.', 'يجب أن يكون رقم الموقع موجبًا.'],
  'Wetter-Stadt ist erforderlich.': ['Hava durumu yeri gerekli.', 'A weather location is required.', 'موقع الطقس مطلوب.'],
  'Slug existiert bereits.': ['Bu kimlik zaten kullanılıyor.', 'This identifier already exists.', 'هذا المعرّف مستخدم بالفعل.'],
  'Ungültige Version.': ['Geçersiz sürüm.', 'Invalid version.', 'إصدار غير صالح.'],
  'Bestätige zuerst das Gerät.': ['Önce cihazı onaylayın.', 'Approve the device first.', 'أكّد الجهاز أولًا.'],
  'Das Gerät hat bereits diese oder eine neuere Version.': ['Cihazda zaten bu veya daha yeni bir sürüm var.', 'The device already has this or a newer version.', 'الجهاز لديه هذا الإصدار أو إصدار أحدث.'],
  'Das Bild ist zu groß.': ['Resim çok büyük.', 'The image is too large.', 'الصورة كبيرة جدًا.'],
  'Bitte ein Bild als JPG, PNG oder WebP hochladen.': ['Lütfen JPG, PNG veya WebP biçiminde bir resim yükleyin.', 'Please upload a JPG, PNG or WebP image.', 'يرجى رفع صورة بصيغة JPG أو PNG أو WebP.'],
  'Mehr als 20 Bilder gehen nicht. Bitte zuerst ein altes löschen.': ['En fazla 20 resim yüklenebilir. Lütfen önce eski bir resmi silin.', 'No more than 20 images are possible. Please delete an old one first.', 'الحد الأقصى 20 صورة. يرجى حذف صورة قديمة أولًا.'],
  'Dieses Bild ist schon hochgeladen.': ['Bu resim zaten yüklenmiş.', 'This image has already been uploaded.', 'هذه الصورة مرفوعة بالفعل.'],
  'Die Endzeit ist ungültig.': ['Bitiş zamanı geçersiz.', 'The end time is invalid.', 'وقت الانتهاء غير صالح.'],
  'Die Endzeit liegt in der Vergangenheit.': ['Bitiş zamanı geçmişte.', 'The end time is in the past.', 'وقت الانتهاء في الماضي.'],
  'Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.': ['Çok fazla hatalı deneme. Lütfen 15 dakika sonra tekrar deneyin.', 'Too many failed attempts. Please try again in 15 minutes.', 'محاولات خاطئة كثيرة. يرجى المحاولة بعد 15 دقيقة.'],
  'Interner Fehler, Details im Server-Log.': ['Sunucu hatası, ayrıntılar sunucu günlüğünde.', 'Internal error, see the server log for details.', 'خطأ داخلي، التفاصيل في سجل الخادم.'],
};

const LANGUAGES = { de: ['Deutsch', 'de-DE'], tr: ['Türkçe', 'tr-TR'], en: ['English', 'en-GB'], ar: ['العربية', 'ar-u-nu-latn'] };
const LANG = (() => {
  let saved;
  try { saved = localStorage.getItem('MD_LANG'); } catch { /* ohne Speicher weiter */ }
  return [saved, ...navigator.languages.map(code => code.slice(0, 2))].find(code => LANGUAGES[code]) || 'de';
})();
const LOCALE = LANGUAGES[LANG][1];
document.documentElement.lang = LANG;
document.documentElement.dir = LANG === 'ar' ? 'rtl' : 'ltr';

/** Übersetzt einen festen Text, zum Beispiel eine Meldung des Servers. Unbekanntes bleibt deutsch. */
function translate(text, ...values) {
  const found = LANG === 'de' ? text : TEXTS[text]?.[['tr', 'en', 'ar'].indexOf(LANG)] ?? text;
  return found.replace(/\{(\d)\}/g, (_, index) => values[index]);
}
/** t`Bis ${zeit} Uhr` sucht den Text "Bis {0} Uhr". */
const t = (parts, ...values) => translate(parts.reduce((text, part, index) => `${text}{${index - 1}}${part}`), ...values);

// Sprachwahl in der Kopfzeile und auf der Anmeldeseite
function languagePicker() {
  return `<label class="lang"><span aria-hidden="true">${LANG.toUpperCase()}</span><select aria-label="${t`Sprache`}">${Object.entries(LANGUAGES).map(([code, [name]]) => `<option value="${code}" ${code === LANG ? 'selected' : ''}>${name}</option>`).join('')}</select></label>`;
}
document.addEventListener('change', event => {
  if (!event.target.closest('.lang')) return;
  try { localStorage.setItem('MD_LANG', event.target.value); } catch { /* ohne Speicher weiter */ }
  location.reload();
});

// Fest in der Seite stehende Texte
document.querySelectorAll('[data-t]').forEach(el => { el.textContent = translate(el.textContent); });
document.querySelectorAll('[aria-label]').forEach(el => { el.ariaLabel = translate(el.ariaLabel); });
document.title = 'MosqueScreen ' + translate(document.body.dataset.title);
document.querySelector('.bar button').insertAdjacentHTML('beforebegin', languagePicker());
