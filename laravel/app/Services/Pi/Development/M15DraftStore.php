<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;
use RuntimeException;
use InvalidArgumentException;
/** Private, local, per-user/context draft. No DB, raw analytics, or credentials. */
final class M15DraftStore {
    public const FIELDS=['title','question','evidence','analysis','evaluation','recommendation','conclusion'];
    // FE04: identity catalogue only. Historical BPS domain snapshot; not administrative equivalence.
    public static function regionCatalogue(array $canonical):array {
        $snapshot=[
        '0000'=>'Indonesia',
        '1100'=>'Aceh',
        '1101'=>'Kabupaten Simeulue · Aceh',
        '1102'=>'Kabupaten Aceh Singkil · Aceh',
        '1103'=>'Kabupaten Aceh Selatan · Aceh',
        '1104'=>'Kabupaten Aceh Tenggara · Aceh',
        '1105'=>'Kabupaten Aceh Timur · Aceh',
        '1106'=>'Kabupaten Aceh Tengah · Aceh',
        '1107'=>'Kabupaten Aceh Barat · Aceh',
        '1108'=>'Kabupaten Aceh Besar · Aceh',
        '1109'=>'Kabupaten Pidie · Aceh',
        '1110'=>'Kabupaten Bireuen · Aceh',
        '1111'=>'Kabupaten Aceh Utara · Aceh',
        '1112'=>'Kabupaten Aceh Barat Daya · Aceh',
        '1113'=>'Kabupaten Gayo Lues · Aceh',
        '1114'=>'Kabupaten Aceh Tamiang · Aceh',
        '1115'=>'Kabupaten Nagan Raya · Aceh',
        '1116'=>'Kabupaten Aceh Jaya · Aceh',
        '1117'=>'Kabupaten Bener Meriah · Aceh',
        '1118'=>'Kabupaten Pidie Jaya · Aceh',
        '1171'=>'Kota Banda Aceh · Aceh',
        '1172'=>'Kota Sabang · Aceh',
        '1173'=>'Kota Langsa · Aceh',
        '1174'=>'Kota Lhokseumawe · Aceh',
        '1175'=>'Kota Subulussalam · Aceh',
        '1200'=>'Sumatera Utara',
        '1201'=>'Kabupaten Nias · Sumatera Utara',
        '1202'=>'Kabupaten Mandailing Natal · Sumatera Utara',
        '1203'=>'Kabupaten Tapanuli Selatan · Sumatera Utara',
        '1204'=>'Kabupaten Tapanuli Tengah · Sumatera Utara',
        '1205'=>'Kabupaten Tapanuli Utara · Sumatera Utara',
        '1206'=>'Kabupaten Toba · Sumatera Utara',
        '1207'=>'Kabupaten Labuhan Batu · Sumatera Utara',
        '1208'=>'Kabupaten Asahan · Sumatera Utara',
        '1209'=>'Kabupaten Simalungun · Sumatera Utara',
        '1210'=>'Kabupaten Dairi · Sumatera Utara',
        '1211'=>'Kabupaten Karo · Sumatera Utara',
        '1212'=>'Kabupaten Deli Serdang · Sumatera Utara',
        '1213'=>'Kabupaten Langkat · Sumatera Utara',
        '1214'=>'Kabupaten Nias Selatan · Sumatera Utara',
        '1215'=>'Kabupaten Humbang Hasundutan · Sumatera Utara',
        '1216'=>'Kabupaten Pakpak Bharat · Sumatera Utara',
        '1217'=>'Kabupaten Samosir · Sumatera Utara',
        '1218'=>'Kabupaten Serdang Bedagai · Sumatera Utara',
        '1219'=>'Kabupaten Batu Bara · Sumatera Utara',
        '1220'=>'Kabupaten Padang Lawas Utara · Sumatera Utara',
        '1221'=>'Kabupaten Padang Lawas · Sumatera Utara',
        '1222'=>'Kabupaten Labuhan Batu Selatan · Sumatera Utara',
        '1223'=>'Kabupaten Labuhan Batu Utara · Sumatera Utara',
        '1224'=>'Kabupaten Nias Utara · Sumatera Utara',
        '1225'=>'Kabupaten Nias Barat · Sumatera Utara',
        '1271'=>'Kota Sibolga · Sumatera Utara',
        '1272'=>'Kota Tanjung Balai · Sumatera Utara',
        '1273'=>'Kota Pematang Siantar · Sumatera Utara',
        '1274'=>'Kota Tebing Tinggi · Sumatera Utara',
        '1275'=>'Kota Medan · Sumatera Utara',
        '1276'=>'Kota Binjai · Sumatera Utara',
        '1277'=>'Kota Padangsidimpuan · Sumatera Utara',
        '1278'=>'Kota Gunungsitoli · Sumatera Utara',
        '1300'=>'Sumatera Barat',
        '1301'=>'Kabupaten Kepulauan Mentawai · Sumatera Barat',
        '1302'=>'Kabupaten Pesisir Selatan · Sumatera Barat',
        '1303'=>'Kabupaten Solok · Sumatera Barat',
        '1304'=>'Kabupaten Sijunjung · Sumatera Barat',
        '1305'=>'Kabupaten Tanah Datar · Sumatera Barat',
        '1306'=>'Kabupaten Padang Pariaman · Sumatera Barat',
        '1307'=>'Kabupaten Agam · Sumatera Barat',
        '1308'=>'Kabupaten Lima Puluh Kota · Sumatera Barat',
        '1309'=>'Kabupaten Pasaman · Sumatera Barat',
        '1310'=>'Kabupaten Solok Selatan · Sumatera Barat',
        '1311'=>'Kabupaten Dharmasraya · Sumatera Barat',
        '1312'=>'Kabupaten Pasaman Barat · Sumatera Barat',
        '1371'=>'Kota Padang · Sumatera Barat',
        '1372'=>'Kota Solok · Sumatera Barat',
        '1373'=>'Kota Sawah Lunto · Sumatera Barat',
        '1374'=>'Kota Padang Panjang · Sumatera Barat',
        '1375'=>'Kota Bukittinggi · Sumatera Barat',
        '1376'=>'Kota Payakumbuh · Sumatera Barat',
        '1377'=>'Kota Pariaman · Sumatera Barat',
        '1400'=>'Riau',
        '1401'=>'Kabupaten Kuantan Singingi · Riau',
        '1402'=>'Kabupaten Indragiri Hulu · Riau',
        '1403'=>'Kabupaten Indragiri Hilir · Riau',
        '1404'=>'Kabupaten Pelalawan · Riau',
        '1405'=>'Kabupaten S I A K · Riau',
        '1406'=>'Kabupaten Kampar · Riau',
        '1407'=>'Kabupaten Rokan Hulu · Riau',
        '1408'=>'Kabupaten Bengkalis · Riau',
        '1409'=>'Kabupaten Rokan Hilir · Riau',
        '1410'=>'Kabupaten Kepulauan Meranti · Riau',
        '1471'=>'Kota Pekanbaru · Riau',
        '1473'=>'Kota D U M A I · Riau',
        '1500'=>'Jambi',
        '1501'=>'Kabupaten Kerinci · Jambi',
        '1502'=>'Kabupaten Merangin · Jambi',
        '1503'=>'Kabupaten Sarolangun · Jambi',
        '1504'=>'Kabupaten Batang Hari · Jambi',
        '1505'=>'Kabupaten Muaro Jambi · Jambi',
        '1506'=>'Kabupaten Tanjung Jabung Timur · Jambi',
        '1507'=>'Kabupaten Tanjung Jabung Barat · Jambi',
        '1508'=>'Kabupaten Tebo · Jambi',
        '1509'=>'Kabupaten Bungo · Jambi',
        '1571'=>'Kota Jambi · Jambi',
        '1572'=>'Kota Sungai Penuh · Jambi',
        '1600'=>'Sumatera Selatan',
        '1601'=>'Kabupaten Ogan Komering Ulu · Sumatera Selatan',
        '1602'=>'Kabupaten Ogan Komering Ilir · Sumatera Selatan',
        '1603'=>'Kabupaten Muara Enim · Sumatera Selatan',
        '1604'=>'Kabupaten Lahat · Sumatera Selatan',
        '1605'=>'Kabupaten Musi Rawas · Sumatera Selatan',
        '1606'=>'Kabupaten Musi Banyuasin · Sumatera Selatan',
        '1607'=>'Kabupaten Banyu Asin · Sumatera Selatan',
        '1608'=>'Kabupaten Ogan Komering Ulu Selatan · Sumatera Selatan',
        '1609'=>'Kabupaten Ogan Komering Ulu Timur · Sumatera Selatan',
        '1610'=>'Kabupaten Ogan Ilir · Sumatera Selatan',
        '1611'=>'Kabupaten Empat Lawang · Sumatera Selatan',
        '1612'=>'Kabupaten Penukal Abab Lematang Ilir · Sumatera Selatan',
        '1613'=>'Kabupaten Musi Rawas Utara · Sumatera Selatan',
        '1671'=>'Kota Palembang · Sumatera Selatan',
        '1672'=>'Kota Prabumulih · Sumatera Selatan',
        '1673'=>'Kota Pagar Alam · Sumatera Selatan',
        '1674'=>'Kota Lubuklinggau · Sumatera Selatan',
        '1700'=>'Bengkulu',
        '1701'=>'Kabupaten Bengkulu Selatan · Bengkulu',
        '1702'=>'Kabupaten Rejang Lebong · Bengkulu',
        '1703'=>'Kabupaten Bengkulu Utara · Bengkulu',
        '1704'=>'Kabupaten Kaur · Bengkulu',
        '1705'=>'Kabupaten Seluma · Bengkulu',
        '1706'=>'Kabupaten Mukomuko · Bengkulu',
        '1707'=>'Kabupaten Lebong · Bengkulu',
        '1708'=>'Kabupaten Kepahiang · Bengkulu',
        '1709'=>'Kabupaten Bengkulu Tengah · Bengkulu',
        '1771'=>'Kota Bengkulu · Bengkulu',
        '1800'=>'Lampung',
        '1801'=>'Kabupaten Lampung Barat · Lampung',
        '1802'=>'Kabupaten Tanggamus · Lampung',
        '1803'=>'Kabupaten Lampung Selatan · Lampung',
        '1804'=>'Kabupaten Lampung Timur · Lampung',
        '1805'=>'Kabupaten Lampung Tengah · Lampung',
        '1806'=>'Kabupaten Lampung Utara · Lampung',
        '1807'=>'Kabupaten Way Kanan · Lampung',
        '1808'=>'Kabupaten Tulangbawang · Lampung',
        '1809'=>'Kabupaten Pesawaran · Lampung',
        '1810'=>'Kabupaten Pringsewu · Lampung',
        '1811'=>'Kabupaten Mesuji · Lampung',
        '1812'=>'Kabupaten Tulang Bawang Barat · Lampung',
        '1813'=>'Kabupaten Pesisir Barat · Lampung',
        '1871'=>'Kota Bandar Lampung · Lampung',
        '1872'=>'Kota Metro · Lampung',
        '1900'=>'Kep. Bangka Belitung',
        '1901'=>'Kabupaten Bangka · Kep. Bangka Belitung',
        '1902'=>'Kabupaten Belitung · Kep. Bangka Belitung',
        '1903'=>'Kabupaten Bangka Barat · Kep. Bangka Belitung',
        '1904'=>'Kabupaten Bangka Tengah · Kep. Bangka Belitung',
        '1905'=>'Kabupaten Bangka Selatan · Kep. Bangka Belitung',
        '1906'=>'Kabupaten Belitung Timur · Kep. Bangka Belitung',
        '1971'=>'Kota Pangkal Pinang · Kep. Bangka Belitung',
        '2100'=>'Kep. Riau',
        '2101'=>'Kabupaten Karimun · Kep. Riau',
        '2102'=>'Kabupaten Bintan · Kep. Riau',
        '2103'=>'Kabupaten Natuna · Kep. Riau',
        '2104'=>'Kabupaten Lingga · Kep. Riau',
        '2105'=>'Kabupaten Kepulauan Anambas · Kep. Riau',
        '2171'=>'Kota B A T A M · Kep. Riau',
        '2172'=>'Kota Tanjung Pinang · Kep. Riau',
        '3100'=>'Dki Jakarta',
        '3101'=>'Kabupaten Kepulauan Seribu · Dki Jakarta',
        '3171'=>'Kota Jakarta Selatan · Dki Jakarta',
        '3172'=>'Kota Jakarta Timur · Dki Jakarta',
        '3173'=>'Kota Jakarta Pusat · Dki Jakarta',
        '3174'=>'Kota Jakarta Barat · Dki Jakarta',
        '3175'=>'Kota Jakarta Utara · Dki Jakarta',
        '3200'=>'Jawa Barat',
        '3201'=>'Kabupaten Bogor · Jawa Barat',
        '3202'=>'Kabupaten Sukabumi · Jawa Barat',
        '3203'=>'Kabupaten Cianjur · Jawa Barat',
        '3204'=>'Kabupaten Bandung · Jawa Barat',
        '3205'=>'Kabupaten Garut · Jawa Barat',
        '3206'=>'Kabupaten Tasikmalaya · Jawa Barat',
        '3207'=>'Kabupaten Ciamis · Jawa Barat',
        '3208'=>'Kabupaten Kuningan · Jawa Barat',
        '3209'=>'Kabupaten Cirebon · Jawa Barat',
        '3210'=>'Kabupaten Majalengka · Jawa Barat',
        '3211'=>'Kabupaten Sumedang · Jawa Barat',
        '3212'=>'Kabupaten Indramayu · Jawa Barat',
        '3213'=>'Kabupaten Subang · Jawa Barat',
        '3214'=>'Kabupaten Purwakarta · Jawa Barat',
        '3215'=>'Kabupaten Karawang · Jawa Barat',
        '3216'=>'Kabupaten Bekasi · Jawa Barat',
        '3217'=>'Kabupaten Bandung Barat · Jawa Barat',
        '3218'=>'Kabupaten Pangandaran · Jawa Barat',
        '3271'=>'Kota Bogor · Jawa Barat',
        '3272'=>'Kota Sukabumi · Jawa Barat',
        '3273'=>'Kota Bandung · Jawa Barat',
        '3274'=>'Kota Cirebon · Jawa Barat',
        '3275'=>'Kota Bekasi · Jawa Barat',
        '3276'=>'Kota Depok · Jawa Barat',
        '3277'=>'Kota Cimahi · Jawa Barat',
        '3278'=>'Kota Tasikmalaya · Jawa Barat',
        '3279'=>'Kota Banjar · Jawa Barat',
        '3300'=>'Jawa Tengah',
        '3301'=>'Kabupaten Cilacap · Jawa Tengah',
        '3302'=>'Kabupaten Banyumas · Jawa Tengah',
        '3303'=>'Kabupaten Purbalingga · Jawa Tengah',
        '3304'=>'Kabupaten Banjarnegara · Jawa Tengah',
        '3305'=>'Kabupaten Kebumen · Jawa Tengah',
        '3306'=>'Kabupaten Purworejo · Jawa Tengah',
        '3307'=>'Kabupaten Wonosobo · Jawa Tengah',
        '3308'=>'Kabupaten Magelang · Jawa Tengah',
        '3309'=>'Kabupaten Boyolali · Jawa Tengah',
        '3310'=>'Kabupaten Klaten · Jawa Tengah',
        '3311'=>'Kabupaten Sukoharjo · Jawa Tengah',
        '3312'=>'Kabupaten Wonogiri · Jawa Tengah',
        '3313'=>'Kabupaten Karanganyar · Jawa Tengah',
        '3314'=>'Kabupaten Sragen · Jawa Tengah',
        '3315'=>'Kabupaten Grobogan · Jawa Tengah',
        '3316'=>'Kabupaten Blora · Jawa Tengah',
        '3317'=>'Kabupaten Rembang · Jawa Tengah',
        '3318'=>'Kabupaten Pati · Jawa Tengah',
        '3319'=>'Kabupaten Kudus · Jawa Tengah',
        '3320'=>'Kabupaten Jepara · Jawa Tengah',
        '3321'=>'Kabupaten Demak · Jawa Tengah',
        '3322'=>'Kabupaten Semarang · Jawa Tengah',
        '3323'=>'Kabupaten Temanggung · Jawa Tengah',
        '3324'=>'Kabupaten Kendal · Jawa Tengah',
        '3325'=>'Kabupaten Batang · Jawa Tengah',
        '3326'=>'Kabupaten Pekalongan · Jawa Tengah',
        '3327'=>'Kabupaten Pemalang · Jawa Tengah',
        '3328'=>'Kabupaten Tegal · Jawa Tengah',
        '3329'=>'Kabupaten Brebes · Jawa Tengah',
        '3371'=>'Kota Magelang · Jawa Tengah',
        '3372'=>'Kota Surakarta · Jawa Tengah',
        '3373'=>'Kota Salatiga · Jawa Tengah',
        '3374'=>'Kota Semarang · Jawa Tengah',
        '3375'=>'Kota Pekalongan · Jawa Tengah',
        '3376'=>'Kota Tegal · Jawa Tengah',
        '3400'=>'Di Yogyakarta',
        '3401'=>'Kabupaten Kulon Progo · Di Yogyakarta',
        '3402'=>'Kabupaten Bantul · Di Yogyakarta',
        '3403'=>'Kabupaten Gunung Kidul · Di Yogyakarta',
        '3404'=>'Kabupaten Sleman · Di Yogyakarta',
        '3471'=>'Kota Yogyakarta · Di Yogyakarta',
        '3500'=>'Jawa Timur',
        '3501'=>'Kabupaten Pacitan · Jawa Timur',
        '3502'=>'Kabupaten Ponorogo · Jawa Timur',
        '3503'=>'Kabupaten Trenggalek · Jawa Timur',
        '3504'=>'Kabupaten Tulungagung · Jawa Timur',
        '3505'=>'Kabupaten Blitar · Jawa Timur',
        '3506'=>'Kabupaten Kediri · Jawa Timur',
        '3507'=>'Kabupaten Malang · Jawa Timur',
        '3508'=>'Kabupaten Lumajang · Jawa Timur',
        '3509'=>'Kabupaten Jember · Jawa Timur',
        '3510'=>'Kabupaten Banyuwangi · Jawa Timur',
        '3511'=>'Kabupaten Bondowoso · Jawa Timur',
        '3512'=>'Kabupaten Situbondo · Jawa Timur',
        '3513'=>'Kabupaten Probolinggo · Jawa Timur',
        '3514'=>'Kabupaten Pasuruan · Jawa Timur',
        '3515'=>'Kabupaten Sidoarjo · Jawa Timur',
        '3516'=>'Kabupaten Mojokerto · Jawa Timur',
        '3517'=>'Kabupaten Jombang · Jawa Timur',
        '3518'=>'Kabupaten Nganjuk · Jawa Timur',
        '3519'=>'Kabupaten Madiun · Jawa Timur',
        '3520'=>'Kabupaten Magetan · Jawa Timur',
        '3521'=>'Kabupaten Ngawi · Jawa Timur',
        '3522'=>'Kabupaten Bojonegoro · Jawa Timur',
        '3523'=>'Kabupaten Tuban · Jawa Timur',
        '3524'=>'Kabupaten Lamongan · Jawa Timur',
        '3525'=>'Kabupaten Gresik · Jawa Timur',
        '3526'=>'Kabupaten Bangkalan · Jawa Timur',
        '3527'=>'Kabupaten Sampang · Jawa Timur',
        '3528'=>'Kabupaten Pamekasan · Jawa Timur',
        '3529'=>'Kabupaten Sumenep · Jawa Timur',
        '3571'=>'Kota Kediri · Jawa Timur',
        '3572'=>'Kota Blitar · Jawa Timur',
        '3573'=>'Kota Malang · Jawa Timur',
        '3574'=>'Kota Probolinggo · Jawa Timur',
        '3575'=>'Kota Pasuruan · Jawa Timur',
        '3576'=>'Kota Mojokerto · Jawa Timur',
        '3577'=>'Kota Madiun · Jawa Timur',
        '3578'=>'Kota Surabaya · Jawa Timur',
        '3579'=>'Kota Batu · Jawa Timur',
        '3600'=>'Banten',
        '3601'=>'Kabupaten Pandeglang · Banten',
        '3602'=>'Kabupaten Lebak · Banten',
        '3603'=>'Kabupaten Tangerang · Banten',
        '3604'=>'Kabupaten Serang · Banten',
        '3671'=>'Kota Tangerang · Banten',
        '3672'=>'Kota Cilegon · Banten',
        '3673'=>'Kota Serang · Banten',
        '3674'=>'Kota Tangerang Selatan · Banten',
        '5100'=>'Bali',
        '5101'=>'Kabupaten Jembrana · Bali',
        '5102'=>'Kabupaten Tabanan · Bali',
        '5103'=>'Kabupaten Badung · Bali',
        '5104'=>'Kabupaten Gianyar · Bali',
        '5105'=>'Kabupaten Klungkung · Bali',
        '5106'=>'Kabupaten Bangli · Bali',
        '5107'=>'Kabupaten Karang Asem · Bali',
        '5108'=>'Kabupaten Buleleng · Bali',
        '5171'=>'Kota Denpasar · Bali',
        '5200'=>'Nusa Tenggara Barat',
        '5201'=>'Kabupaten Lombok Barat · Nusa Tenggara Barat',
        '5202'=>'Kabupaten Lombok Tengah · Nusa Tenggara Barat',
        '5203'=>'Kabupaten Lombok Timur · Nusa Tenggara Barat',
        '5204'=>'Kabupaten Sumbawa · Nusa Tenggara Barat',
        '5205'=>'Kabupaten Dompu · Nusa Tenggara Barat',
        '5206'=>'Kabupaten Bima · Nusa Tenggara Barat',
        '5207'=>'Kabupaten Sumbawa Barat · Nusa Tenggara Barat',
        '5208'=>'Kabupaten Lombok Utara · Nusa Tenggara Barat',
        '5271'=>'Kota Mataram · Nusa Tenggara Barat',
        '5272'=>'Kota Bima · Nusa Tenggara Barat',
        '5300'=>'Nusa Tenggara Timur',
        '5301'=>'Kabupaten Sumba Barat · Nusa Tenggara Timur',
        '5302'=>'Kabupaten Sumba Timur · Nusa Tenggara Timur',
        '5303'=>'Kabupaten Kupang · Nusa Tenggara Timur',
        '5304'=>'Kabupaten Timor Tengah Selatan · Nusa Tenggara Timur',
        '5305'=>'Kabupaten Timor Tengah Utara · Nusa Tenggara Timur',
        '5306'=>'Kabupaten Belu · Nusa Tenggara Timur',
        '5307'=>'Kabupaten Alor · Nusa Tenggara Timur',
        '5308'=>'Kabupaten Lembata · Nusa Tenggara Timur',
        '5309'=>'Kabupaten Flores Timur · Nusa Tenggara Timur',
        '5310'=>'Kabupaten Sikka · Nusa Tenggara Timur',
        '5311'=>'Kabupaten Ende · Nusa Tenggara Timur',
        '5312'=>'Kabupaten Ngada · Nusa Tenggara Timur',
        '5313'=>'Kabupaten Manggarai · Nusa Tenggara Timur',
        '5314'=>'Kabupaten Rote Ndao · Nusa Tenggara Timur',
        '5315'=>'Kabupaten Manggarai Barat · Nusa Tenggara Timur',
        '5316'=>'Kabupaten Sumba Tengah · Nusa Tenggara Timur',
        '5317'=>'Kabupaten Sumba Barat Daya · Nusa Tenggara Timur',
        '5318'=>'Kabupaten Nagekeo · Nusa Tenggara Timur',
        '5319'=>'Kabupaten Manggarai Timur · Nusa Tenggara Timur',
        '5320'=>'Kabupaten Sabu Raijua · Nusa Tenggara Timur',
        '5321'=>'Kabupaten Malaka · Nusa Tenggara Timur',
        '5371'=>'Kota Kupang · Nusa Tenggara Timur',
        '6100'=>'Kalimantan Barat',
        '6101'=>'Kabupaten Sambas · Kalimantan Barat',
        '6102'=>'Kabupaten Bengkayang · Kalimantan Barat',
        '6103'=>'Kabupaten Landak · Kalimantan Barat',
        '6104'=>'Kabupaten Mempawah · Kalimantan Barat',
        '6105'=>'Kabupaten Sanggau · Kalimantan Barat',
        '6106'=>'Kabupaten Ketapang · Kalimantan Barat',
        '6107'=>'Kabupaten Sintang · Kalimantan Barat',
        '6108'=>'Kabupaten Kapuas Hulu · Kalimantan Barat',
        '6109'=>'Kabupaten Sekadau · Kalimantan Barat',
        '6110'=>'Kabupaten Melawi · Kalimantan Barat',
        '6111'=>'Kabupaten Kayong Utara · Kalimantan Barat',
        '6112'=>'Kabupaten Kubu Raya · Kalimantan Barat',
        '6171'=>'Kota Pontianak · Kalimantan Barat',
        '6172'=>'Kota Singkawang · Kalimantan Barat',
        '6200'=>'Kalimantan Tengah',
        '6201'=>'Kabupaten Kotawaringin Barat · Kalimantan Tengah',
        '6202'=>'Kabupaten Kotawaringin Timur · Kalimantan Tengah',
        '6203'=>'Kabupaten Kapuas · Kalimantan Tengah',
        '6204'=>'Kabupaten Barito Selatan · Kalimantan Tengah',
        '6205'=>'Kabupaten Barito Utara · Kalimantan Tengah',
        '6206'=>'Kabupaten Sukamara · Kalimantan Tengah',
        '6207'=>'Kabupaten Lamandau · Kalimantan Tengah',
        '6208'=>'Kabupaten Seruyan · Kalimantan Tengah',
        '6209'=>'Kabupaten Katingan · Kalimantan Tengah',
        '6210'=>'Kabupaten Pulang Pisau · Kalimantan Tengah',
        '6211'=>'Kabupaten Gunung Mas · Kalimantan Tengah',
        '6212'=>'Kabupaten Barito Timur · Kalimantan Tengah',
        '6213'=>'Kabupaten Murung Raya · Kalimantan Tengah',
        '6271'=>'Kota Palangka Raya · Kalimantan Tengah',
        '6300'=>'Kalimantan Selatan',
        '6301'=>'Kabupaten Tanah Laut · Kalimantan Selatan',
        '6302'=>'Kabupaten Kota Baru · Kalimantan Selatan',
        '6303'=>'Kabupaten Banjar · Kalimantan Selatan',
        '6304'=>'Kabupaten Barito Kuala · Kalimantan Selatan',
        '6305'=>'Kabupaten Tapin · Kalimantan Selatan',
        '6306'=>'Kabupaten Hulu Sungai Selatan · Kalimantan Selatan',
        '6307'=>'Kabupaten Hulu Sungai Tengah · Kalimantan Selatan',
        '6308'=>'Kabupaten Hulu Sungai Utara · Kalimantan Selatan',
        '6309'=>'Kabupaten Tabalong · Kalimantan Selatan',
        '6310'=>'Kabupaten Tanah Bumbu · Kalimantan Selatan',
        '6311'=>'Kabupaten Balangan · Kalimantan Selatan',
        '6371'=>'Kota Banjarmasin · Kalimantan Selatan',
        '6372'=>'Kota Banjar Baru · Kalimantan Selatan',
        '6400'=>'Kalimantan Timur',
        '6401'=>'Kabupaten Paser · Kalimantan Timur',
        '6402'=>'Kabupaten Kutai Barat · Kalimantan Timur',
        '6403'=>'Kabupaten Kutai Kartanegara · Kalimantan Timur',
        '6404'=>'Kabupaten Kutai Timur · Kalimantan Timur',
        '6405'=>'Kabupaten Berau · Kalimantan Timur',
        '6409'=>'Kabupaten Penajam Paser Utara · Kalimantan Timur',
        '6411'=>'Kabupaten Mahakam Ulu · Kalimantan Timur',
        '6471'=>'Kota Balikpapan · Kalimantan Timur',
        '6472'=>'Kota Samarinda · Kalimantan Timur',
        '6474'=>'Kota Bontang · Kalimantan Timur',
        '6500'=>'Kalimantan Utara',
        '6501'=>'Kabupaten Malinau · Kalimantan Utara',
        '6502'=>'Kabupaten Bulungan · Kalimantan Utara',
        '6503'=>'Kabupaten Tana Tidung · Kalimantan Utara',
        '6504'=>'Kabupaten Nunukan · Kalimantan Utara',
        '6571'=>'Kota Tarakan · Kalimantan Utara',
        '7100'=>'Sulawesi Utara',
        '7101'=>'Kabupaten Bolaang Mongondow · Sulawesi Utara',
        '7102'=>'Kabupaten Minahasa · Sulawesi Utara',
        '7103'=>'Kabupaten Kepulauan Sangihe · Sulawesi Utara',
        '7104'=>'Kabupaten Kepulauan Talaud · Sulawesi Utara',
        '7105'=>'Kabupaten Minahasa Selatan · Sulawesi Utara',
        '7106'=>'Kabupaten Minahasa Utara · Sulawesi Utara',
        '7107'=>'Kabupaten Bolaang Mongondow Utara · Sulawesi Utara',
        '7108'=>'Kabupaten Siau Tagulandang Biaro · Sulawesi Utara',
        '7109'=>'Kabupaten Minahasa Tenggara · Sulawesi Utara',
        '7110'=>'Kabupaten Bolaang Mongondow Selatan · Sulawesi Utara',
        '7111'=>'Kabupaten Bolaang Mongondow Timur · Sulawesi Utara',
        '7171'=>'Kota Manado · Sulawesi Utara',
        '7172'=>'Kota Bitung · Sulawesi Utara',
        '7173'=>'Kota Tomohon · Sulawesi Utara',
        '7174'=>'Kota Kotamobagu · Sulawesi Utara',
        '7200'=>'Sulawesi Tengah',
        '7201'=>'Kabupaten Banggai Kepulauan · Sulawesi Tengah',
        '7202'=>'Kabupaten Banggai · Sulawesi Tengah',
        '7203'=>'Kabupaten Morowali · Sulawesi Tengah',
        '7204'=>'Kabupaten Poso · Sulawesi Tengah',
        '7205'=>'Kabupaten Donggala · Sulawesi Tengah',
        '7206'=>'Kabupaten Toli-Toli · Sulawesi Tengah',
        '7207'=>'Kabupaten Buol · Sulawesi Tengah',
        '7208'=>'Kabupaten Parigi Moutong · Sulawesi Tengah',
        '7209'=>'Kabupaten Tojo Una-Una · Sulawesi Tengah',
        '7210'=>'Kabupaten Sigi · Sulawesi Tengah',
        '7211'=>'Kabupaten Banggai Laut · Sulawesi Tengah',
        '7212'=>'Kabupaten Morowali Utara · Sulawesi Tengah',
        '7271'=>'Kota Palu · Sulawesi Tengah',
        '7300'=>'Sulawesi Selatan',
        '7301'=>'Kabupaten Kepulauan Selayar · Sulawesi Selatan',
        '7302'=>'Kabupaten Bulukumba · Sulawesi Selatan',
        '7303'=>'Kabupaten Bantaeng · Sulawesi Selatan',
        '7304'=>'Kabupaten Jeneponto · Sulawesi Selatan',
        '7305'=>'Kabupaten Takalar · Sulawesi Selatan',
        '7306'=>'Kabupaten Gowa · Sulawesi Selatan',
        '7307'=>'Kabupaten Sinjai · Sulawesi Selatan',
        '7308'=>'Kabupaten Maros · Sulawesi Selatan',
        '7309'=>'Kabupaten Pangkajene Dan Kepulauan · Sulawesi Selatan',
        '7310'=>'Kabupaten Barru · Sulawesi Selatan',
        '7311'=>'Kabupaten Bone · Sulawesi Selatan',
        '7312'=>'Kabupaten Soppeng · Sulawesi Selatan',
        '7313'=>'Kabupaten Wajo · Sulawesi Selatan',
        '7314'=>'Kabupaten Sidenreng Rappang · Sulawesi Selatan',
        '7315'=>'Kabupaten Pinrang · Sulawesi Selatan',
        '7316'=>'Kabupaten Enrekang · Sulawesi Selatan',
        '7317'=>'Kabupaten Luwu · Sulawesi Selatan',
        '7318'=>'Kabupaten Tana Toraja · Sulawesi Selatan',
        '7322'=>'Kabupaten Luwu Utara · Sulawesi Selatan',
        '7325'=>'Kabupaten Luwu Timur · Sulawesi Selatan',
        '7326'=>'Kabupaten Toraja Utara · Sulawesi Selatan',
        '7371'=>'Kota Makassar · Sulawesi Selatan',
        '7372'=>'Kota Parepare · Sulawesi Selatan',
        '7373'=>'Kota Palopo · Sulawesi Selatan',
        '7400'=>'Sulawesi Tenggara',
        '7401'=>'Kabupaten Buton · Sulawesi Tenggara',
        '7402'=>'Kabupaten Muna · Sulawesi Tenggara',
        '7403'=>'Kabupaten Konawe · Sulawesi Tenggara',
        '7404'=>'Kabupaten Kolaka · Sulawesi Tenggara',
        '7405'=>'Kabupaten Konawe Selatan · Sulawesi Tenggara',
        '7406'=>'Kabupaten Bombana · Sulawesi Tenggara',
        '7407'=>'Kabupaten Wakatobi · Sulawesi Tenggara',
        '7408'=>'Kabupaten Kolaka Utara · Sulawesi Tenggara',
        '7409'=>'Kabupaten Buton Utara · Sulawesi Tenggara',
        '7410'=>'Kabupaten Konawe Utara · Sulawesi Tenggara',
        '7411'=>'Kabupaten Kolaka Timur · Sulawesi Tenggara',
        '7412'=>'Kabupaten Konawe Kepulauan · Sulawesi Tenggara',
        '7413'=>'Kabupaten Muna Barat · Sulawesi Tenggara',
        '7414'=>'Kabupaten Buton Tengah · Sulawesi Tenggara',
        '7415'=>'Kabupaten Buton Selatan · Sulawesi Tenggara',
        '7471'=>'Kota Kendari · Sulawesi Tenggara',
        '7472'=>'Kota Baubau · Sulawesi Tenggara',
        '7500'=>'Gorontalo',
        '7501'=>'Kabupaten Boalemo · Gorontalo',
        '7502'=>'Kabupaten Gorontalo · Gorontalo',
        '7503'=>'Kabupaten Pohuwato · Gorontalo',
        '7504'=>'Kabupaten Bone Bolango · Gorontalo',
        '7505'=>'Kabupaten Gorontalo Utara · Gorontalo',
        '7571'=>'Kota Gorontalo · Gorontalo',
        '7600'=>'Sulawesi Barat',
        '7601'=>'Kabupaten Majene · Sulawesi Barat',
        '7602'=>'Kabupaten Polewali Mandar · Sulawesi Barat',
        '7603'=>'Kabupaten Mamasa · Sulawesi Barat',
        '7604'=>'Kabupaten Mamuju · Sulawesi Barat',
        '7605'=>'Kabupaten Pasangkayu · Sulawesi Barat',
        '7606'=>'Kabupaten Mamuju Tengah · Sulawesi Barat',
        '8100'=>'Maluku',
        '8101'=>'Kabupaten Maluku Tenggara Barat · Maluku',
        '8102'=>'Kabupaten Maluku Tenggara · Maluku',
        '8103'=>'Kabupaten Maluku Tengah · Maluku',
        '8104'=>'Kabupaten Buru · Maluku',
        '8105'=>'Kabupaten Kepulauan Aru · Maluku',
        '8106'=>'Kabupaten Seram Bagian Barat · Maluku',
        '8107'=>'Kabupaten Seram Bagian Timur · Maluku',
        '8108'=>'Kabupaten Maluku Barat Daya · Maluku',
        '8109'=>'Kabupaten Buru Selatan · Maluku',
        '8171'=>'Kota Ambon · Maluku',
        '8172'=>'Kota Tual · Maluku',
        '8200'=>'Maluku Utara',
        '8201'=>'Kabupaten Halmahera Barat · Maluku Utara',
        '8202'=>'Kabupaten Halmahera Tengah · Maluku Utara',
        '8203'=>'Kabupaten Kepulauan Sula · Maluku Utara',
        '8204'=>'Kabupaten Halmahera Selatan · Maluku Utara',
        '8205'=>'Kabupaten Halmahera Utara · Maluku Utara',
        '8206'=>'Kabupaten Halmahera Timur · Maluku Utara',
        '8207'=>'Kabupaten Pulau Morotai · Maluku Utara',
        '8208'=>'Kabupaten Pulau Taliabu · Maluku Utara',
        '8271'=>'Kota Ternate · Maluku Utara',
        '8272'=>'Kota Tidore Kepulauan · Maluku Utara',
        '9100'=>'Papua Barat',
        '9101'=>'Kabupaten Fakfak · Papua Barat',
        '9102'=>'Kabupaten Kaimana · Papua Barat',
        '9103'=>'Kabupaten Teluk Wondama · Papua Barat',
        '9104'=>'Kabupaten Teluk Bintuni · Papua Barat',
        '9105'=>'Kabupaten Manokwari · Papua Barat',
        '9106'=>'Kabupaten Sorong Selatan · Papua Barat',
        '9107'=>'Kabupaten Sorong · Papua Barat',
        '9108'=>'Kabupaten Raja Ampat · Papua Barat',
        '9109'=>'Kabupaten Tambrauw · Papua Barat',
        '9110'=>'Kabupaten Maybrat · Papua Barat',
        '9111'=>'Kabupaten Manokwari Selatan · Papua Barat',
        '9112'=>'Kabupaten Pegunungan Arfak · Papua Barat',
        '9171'=>'Kota Sorong · Papua Barat',
        '9400'=>'Papua',
        '9401'=>'Kabupaten Merauke · Papua',
        '9402'=>'Kabupaten Jayawijaya · Papua',
        '9403'=>'Kabupaten Jayapura · Papua',
        '9404'=>'Kabupaten Nabire · Papua',
        '9408'=>'Kabupaten Kepulauan Yapen · Papua',
        '9409'=>'Kabupaten Biak Numfor · Papua',
        '9410'=>'Kabupaten Paniai · Papua',
        '9411'=>'Kabupaten Puncak Jaya · Papua',
        '9412'=>'Kabupaten Mimika · Papua',
        '9413'=>'Kabupaten Boven Digoel · Papua',
        '9414'=>'Kabupaten Mappi · Papua',
        '9415'=>'Kabupaten Asmat · Papua',
        '9416'=>'Kabupaten Yahukimo · Papua',
        '9417'=>'Kabupaten Pegunungan Bintang · Papua',
        '9418'=>'Kabupaten Tolikara · Papua',
        '9419'=>'Kabupaten Sarmi · Papua',
        '9420'=>'Kabupaten Keerom · Papua',
        '9426'=>'Kabupaten Waropen · Papua',
        '9427'=>'Kabupaten Supiori · Papua',
        '9428'=>'Kabupaten Mamberamo Raya · Papua',
        '9429'=>'Kabupaten Nduga · Papua',
        '9430'=>'Kabupaten Lanny Jaya · Papua',
        '9431'=>'Kabupaten Mamberamo Tengah · Papua',
        '9432'=>'Kabupaten Yalimo · Papua',
        '9433'=>'Kabupaten Puncak · Papua',
        '9434'=>'Kabupaten Dogiyai · Papua',
        '9435'=>'Kabupaten Intan Jaya · Papua',
        '9436'=>'Kabupaten Deiyai · Papua',
        '9471'=>'Kota Jayapura · Papua',
        ];
        return array_replace($snapshot,$canonical);
    }
    public const MAX_STUDIES=15;
    public static function registryKey(string $tenant,string $user,string $work):string {
        if($tenant===''||$user===''||!in_array($work,['auditor','planner'],true))throw new InvalidArgumentException('Invalid identity');
        return hash('sha256',json_encode(['pi-fe04-registry',$tenant,$user,$work],JSON_THROW_ON_ERROR));
    }
    public static function studyKey(string $tenant,string $user,array $context,string $work,string $record,string $id):string {
        $base=self::scopedKey($tenant,$user,$context,$work,$record);
        if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new InvalidArgumentException('Invalid study');
        return hash('sha256',json_encode(['pi-fe04-study',$base,$id],JSON_THROW_ON_ERROR));
    }
    public const ANALYTICAL_TASKS=['data','trend','forecast','sae','spatial','evaluation','recommendation','causal','portfolio'];
    public static function analyticalSnapshot(array $receipt,array $context,string $task,string $priorHash,string $priorTime):array {
        $digest=$receipt['receipt_sha256']??'';$raw=$receipt;unset($raw['receipt_sha256']);
        $timestamp=strtotime($priorTime);
        if(!in_array($task,self::ANALYTICAL_TASKS,true)||!preg_match('/^[a-f0-9]{64}$/D',$digest)||!hash_equals($digest,M12Integration::digest($raw))||
           !preg_match('/^[a-f0-9]{64}$/D',$priorHash)||$timestamp===false||abs(time()-$timestamp)>1800||
           ($receipt['schema']??'')!=='PI_M12_WORKSPACE_EVIDENCE_V2'||($receipt['run']??'')!=='task'||($receipt['task']??null)!==$task||
           ($receipt['scope']??'')!=='CURRENT_REQUEST_AUTHORIZED_LOCAL_READ_ONLY'||($receipt['semantic_join']??'')!=='HOLD'||($receipt['production_admission']??null)!==false||
           ($receipt['context']['region']??null)!==$context['region']||(int)($receipt['context']['year']??0)!==(int)$context['year']||
           ($receipt['context']['scope']??'')!==$context['scope']||($receipt['context']['archive']??null)!==''||($receipt['context']['indicator']??null)!=='')
            throw new InvalidArgumentException('Invalid analytical receipt');
        // Re-run server-side; only allow the prior display receipt if its content
        // is still identical, ignoring solely the server generation timestamp.
        $same=$raw;$same['generated_at']=$priorTime;
        if(!hash_equals($priorHash,M12Integration::digest($same)))throw new InvalidArgumentException('Analytical result changed');
        $q=$receipt['results']['task']??null;
        if(!is_array($q)||($q['task']??'')!==$task||($q['region']??'')!==$context['region']||(int)($q['year']??0)!==(int)$context['year']||
            ($q['scope']??'')!==$context['scope']||($q['production_admission']??null)!==false||($q['certified']??null)!==false||
            !in_array($q['status']??'', ['AVAILABLE_SCOPED','HOLD_TASK_INPUT','REVIEW_ONLY_ABSTAIN'],true)||
            !is_array($q['rows']??null)||!array_is_list($q['rows'])||count($q['rows'])>50||!is_int($q['total_rows']??null)||$q['total_rows']<count($q['rows'])||
            !in_array($q['source_mode']??'', ['CURRENT_LOCAL_SOURCE','ARCHIVED_ACTUAL_DIAGNOSTIC'],true))
            throw new InvalidArgumentException('Task unavailable');
        if(($q['status']==='AVAILABLE_SCOPED'&&$q['total_rows']===0)||($q['status']==='HOLD_TASK_INPUT'&&$q['total_rows']!==0))throw new InvalidArgumentException('Invalid task count');
        return ['task'=>$task,'source_status'=>$q['status'],'source_mode'=>$q['source_mode'],'row_count'=>$q['total_rows'],'shown_count'=>count($q['rows']),
            'receipt_sha256'=>$digest,'display_receipt_sha256'=>$priorHash,'result_sha256'=>M12Integration::digest($q),'checked_at'=>gmdate('c'),
            'status'=>'REFERENCE_ONLY','semantic_join'=>'HOLD','production_admission'=>false];
    }
    public static function analyticalList(array $draft):array {
        $raw=$draft['notes']['analysis']??'';$list=$raw===''?[]:json_decode($raw,true,20,JSON_THROW_ON_ERROR);
        if(!is_array($list)||!array_is_list($list)||count($list)>count(self::ANALYTICAL_TASKS))throw new RuntimeException('Invalid analysis registry');
        $seen=[];
        foreach($list as $item){if(!is_array($item)||!in_array($item['task']??'',self::ANALYTICAL_TASKS,true)||isset($seen[$item['task']])||!preg_match('/^[a-f0-9]{64}$/D',$item['receipt_sha256']??'')||($item['status']??'')!=='REFERENCE_ONLY'||($item['semantic_join']??'')!=='HOLD'||($item['production_admission']??null)!==false)throw new RuntimeException('Invalid analysis snapshot');$seen[$item['task']]=true;}
        return $list;
    }
    public static function changeAnalytical(string $dir,string $key,int $version,string $task,?array $snapshot):array {
        if(!in_array($task,self::ANALYTICAL_TASKS,true)||($snapshot!==null&&($snapshot['task']??null)!==$task))throw new InvalidArgumentException('Invalid task');
        $old=self::read($dir,$key);if($old['version']!==$version)return ['conflict'=>true,'draft'=>$old];
        $list=array_values(array_filter(self::analyticalList($old),fn($x)=>$x['task']!==$task));
        if($snapshot!==null)$list[]=$snapshot;
        return self::save($dir,$key,$version,['analysis'=>json_encode($list,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
    }
    public const MAX_EVIDENCE=10;
    // Store only bounded, server-retrieved references; not a substantive finding.
    public static function evidenceList(array $draft):array {
        $raw=$draft['notes']['analysis']??'';
        $v=$raw===''?[]:json_decode($raw,true,20,JSON_THROW_ON_ERROR);
        if(!is_array($v)||!array_is_list($v)||count($v)>self::MAX_EVIDENCE)throw new RuntimeException('Invalid evidence list');
        foreach($v as $item)if(!is_array($item)||!preg_match('/^[a-f0-9]{64}$/D',$item['key']??'')||!in_array($item['kind']??'', ['fact','archive'],true)||!preg_match('/^[a-f0-9]{64}$/D',$item['receipt_sha256']??''))throw new RuntimeException('Invalid evidence reference');
        return $v;
    }
    public static function evidenceReference(array $receipt,array $c,string $kind,string $id,string $sourceHash,string $rowHash=''):array {
        $digest=$receipt['receipt_sha256']??'';$copy=$receipt;unset($copy['receipt_sha256']);
        if(!preg_match('/^[a-f0-9]{64}$/D',$digest)||!hash_equals($digest,M12Integration::digest($copy))||
            ($receipt['schema']??'')!=='PI_M12_WORKSPACE_EVIDENCE_V2'||($receipt['production_admission']??null)!==false||
            ($receipt['semantic_join']??'')!=='HOLD'||($receipt['scope']??'')!=='CURRENT_REQUEST_AUTHORIZED_LOCAL_READ_ONLY'||
            ($receipt['context']['region']??null)!==$c['region']||(int)($receipt['context']['year']??0)!==(int)$c['year']||($receipt['context']['scope']??null)!==$c['scope'])
            throw new InvalidArgumentException('Invalid engine receipt');
        if($kind==='fact'){
            if(!in_array($receipt['run']??'', ['analysis','search'],true)||($receipt['context']['archive']??'')!=='')throw new InvalidArgumentException('Invalid fact context');
            foreach($receipt['results']['facts']??[] as $f){
                if(($f['id']??null)!==$id||($f['binding']??'')!=='LOCAL_ROW_REFERENCE_ONLY')continue;
                $ref=$f['ref']??[];$source=strtolower($ref['model_sha256']??$ref['file_sha256']??'');$row=strtolower($ref['row_sha256']??$ref['rows_sha256']??'');
                if(!in_array($ref['type']??'', ['M10_READ_MODEL_ROW','M10_TEMPORAL_ROWS'],true)||!preg_match('/^[a-f0-9]{64}$/D',$source)||!preg_match('/^[a-f0-9]{64}$/D',$row)||!hash_equals($source,$sourceHash)||!hash_equals($row,$rowHash))throw new InvalidArgumentException('Changed source');
                $label=mb_strcut((string)($f['indicator']??'Statistik'),0,120,'UTF-8');
                return ['key'=>hash('sha256',json_encode([$kind,$id,$source,$row],JSON_THROW_ON_ERROR)),'kind'=>$kind,'source_id'=>$id,'label'=>$label,'source_sha256'=>$source,'row_sha256'=>$row,'receipt_sha256'=>$digest,'status'=>'REFERENCE_ONLY','captured_at'=>gmdate('c')];
            }
        }elseif($kind==='archive'){
            $a=$receipt['results']['archive']??[];$source=strtolower($a['source_sha256']??'');
            if(($receipt['run']??'')!=='search'||strtolower($receipt['context']['archive']??'')!==strtolower($id)||strtolower($a['archive_id']??'')!==strtolower($id)||($a['archive_basis']??'')!=='INDEPENDENT_SEGMENTED_CANDIDATE'||($a['match_count']??0)<1||!preg_match('/^[a-f0-9]{64}$/D',$source)||!hash_equals($source,$sourceHash))throw new InvalidArgumentException('Archive unavailable');
            $query=(string)($receipt['query']??'');
            if($query===''||strlen($query)>120)throw new InvalidArgumentException('Query exceeds reference limit');
            return ['key'=>hash('sha256',json_encode([$kind,strtolower($id),$source,$query],JSON_THROW_ON_ERROR)),'kind'=>$kind,'source_id'=>strtolower($id),'label'=>mb_strcut($query,0,120,'UTF-8'),'source_sha256'=>$source,'receipt_sha256'=>$digest,'status'=>'INDEX_MATCH_ONLY','captured_at'=>gmdate('c')];
        }
        throw new InvalidArgumentException('Source unavailable');
    }
    public static function changeEvidence(string $dir,string $key,int $version,?array $entry,?string $remove):array {
        $old=self::read($dir,$key);
        if($old['version']!==$version)return ['conflict'=>true,'draft'=>$old];
        $list=self::evidenceList($old);
        if($remove!==null)$list=array_values(array_filter($list,fn($v)=>$v['key']!==$remove));
        elseif($entry!==null){
            foreach($list as $v)if($v['key']===$entry['key'])return ['conflict'=>false,'draft'=>$old];
            if(count($list)>=self::MAX_EVIDENCE)throw new InvalidArgumentException('Evidence limit');
            $list[]=$entry;
        }else throw new InvalidArgumentException('No operation');
        return self::save($dir,$key,$version,['analysis'=>json_encode($list,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
    }
    public static function registry(array $draft):array {
        $raw=$draft['notes']['analysis']??'';
        $list=$raw===''?[]:json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if(!is_array($list)||!array_is_list($list)||count($list)>self::MAX_STUDIES)throw new RuntimeException('Study registry invalid');
        $seen=[];
        foreach($list as $r){
            if(!is_array($r)||!preg_match('/^[a-f0-9]{32}$/D',$r['id']??'')||isset($seen[$r['id']])||!is_string($r['title']??null)||!preg_match('/^[0-9]{4}$/D',$r['region']??'')||!is_int($r['year']??null)||$r['year']<1900||$r['year']>2100)throw new RuntimeException('Study registry invalid');
            $seen[$r['id']]=true;
        }
        return $list;
    }
    public static function createStudy(string $dir,string $key,int $version,string $title,array $context):array {
        $title=trim($title);
        if($title===''||strlen($title)>240||!preg_match('//u',$title)||preg_match('/[\x00-\x1F\x7F]/',$title))throw new InvalidArgumentException('Invalid study title');
        $old=self::read($dir,$key);
        if($old['version']!==$version)return ['conflict'=>true,'draft'=>$old,'id'=>null];
        $list=self::registry($old);
        if(count($list)>=self::MAX_STUDIES)throw new InvalidArgumentException('Study limit');
        $id=bin2hex(random_bytes(16));
        $list[]=['id'=>$id,'title'=>$title,'region'=>$context['region'],'year'=>(int)$context['year']];
        $r=self::save($dir,$key,$version,['analysis'=>json_encode($list,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        return $r+['id'=>$r['conflict']?null:$id];
    }
    public static function findStudy(string $dir,string $key,string $id):?array {
        foreach(self::registry(self::read($dir,$key)) as $entry)if($entry['id']===$id)return $entry;
        return null;
    }
    public static function progress(array $notes):array {
        $stages=['workspace'=>'question','evidence'=>'evidence','analysis'=>'analysis','evaluation'=>'evaluation','recommendation'=>'recommendation','report'=>'conclusion'];
        $done=[];$next='report';
        foreach($stages as $stage=>$field)if(trim($notes[$field]??'')!=='')$done[]=$stage;
        foreach($stages as $stage=>$field)if(!in_array($stage,$done,true)){$next=$stage;break;}
        return ['written'=>count($done),'next'=>$next,'stages'=>$done];
    }
    public static function ownerKey(string $tenant,string $user,array $context):string {
        if($tenant===''||$user==='')throw new InvalidArgumentException('Invalid identity');
        return hash('sha256',json_encode([$tenant,$user,$context['region'],$context['year'],$context['scope']],JSON_THROW_ON_ERROR));
    }
    // Explicit lenses; existing note key remains the auditor/legacy key.
    public const PERFORMANCE_FIELDS=['indicator','formula','unit','variable','source','period','intervention','output','beneficiaries','outcome','budget','budget_source'];
    public static function scopedKey(string $tenant,string $user,array $context,string $work,string $record):string {
        if(!in_array($work,['auditor','planner'],true)||!in_array($record,['notes','performance','evidence','analytical','pob','decision'],true))throw new InvalidArgumentException('Invalid workspace');
        $base=self::ownerKey($tenant,$user,$context);
        return $work==='auditor'&&$record==='notes'?$base:hash('sha256',json_encode(['pi-workspace-v1',$base,$work,$record],JSON_THROW_ON_ERROR));
    }
    public static function performanceClean(array $input):array {
        if(array_diff(array_keys($input),self::PERFORMANCE_FIELDS))throw new InvalidArgumentException('Unknown performance field');
        $out=[];
        foreach(self::PERFORMANCE_FIELDS as $field){
            $v=$input[$field]??'';
            if(!is_string($v)||strlen($v)>1200||!preg_match('//u',$v)||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$v))throw new InvalidArgumentException('Invalid performance field');
            $out[$field]=trim($v);
        }
        return $out;
    }
    // Reuse existing immutable note fields / versioned local storage; separate key.
    public static function packPerformance(array $input):array {
        $clean=self::performanceClean($input);
        return self::clean(['analysis'=>json_encode($clean,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
    }
    public static function unpackPerformance(array $notes):array {
        if(($notes['analysis']??'')==='')return self::performanceClean([]);
        $v=json_decode($notes['analysis'],true,16,JSON_THROW_ON_ERROR);
        if(!is_array($v))throw new InvalidArgumentException('Invalid performance record');
        return self::performanceClean($v);
    }
    public static function performanceAssessment(array $input):array {
        $p=self::performanceClean($input);
        $groups=['indicator'=>['indicator','formula','unit','variable'],'evidence'=>['source','period'],'intervention'=>['intervention','output','beneficiaries'],'outcome'=>['outcome'],'budget'=>['budget','budget_source']];
        $gaps=[];
        foreach($groups as $group=>$fields){$missing=[];foreach($fields as $field)if($p[$field]==='')$missing[]=$field;$gaps[$group]=$missing;}
        return ['missing'=>$gaps,'structure_complete'=>array_sum(array_map('count',$gaps))===0,
            'status'=>'DRAFT_UNVERIFIED','semantic_join'=>'HOLD','fiscal_amount'=>'HOLD','causal_effect'=>'HOLD','production_admission'=>false];
    }
    // FE07: explicit directed performance graph. No implicit hierarchy or causal admission.
    public const POB_TYPES=['indicator','variable','program','activity','subactivity','rka','output','outcome','beneficiary'];
    public const POB_RELATIONS=['supports','component','targets','funds','delivers','contributes','benefits'];
    public static function pobClean(array $model):array {
        $fail=static function(){throw new InvalidArgumentException('Model kinerja tidak valid atau melampaui batas.');};
        if(array_diff(array_keys($model),['nodes','links']))$fail();
        $nodes=$model['nodes']??[];$links=$model['links']??[];
        if(!is_array($nodes)||!array_is_list($nodes)||count($nodes)>24||!is_array($links)||!array_is_list($links)||count($links)>48)$fail();
        $str=static function($v,int $max)use($fail):string {
            if(!is_string($v)||strlen($v)>$max||!preg_match('//u',$v)||preg_match('/[\x00-\x1F\x7F]/',$v))$fail();
            return trim($v);
        };
        $num=static function($v,bool $money=false)use($fail) {
            if($v===null||$v==='')return null;
            if(!is_int($v)&&!is_float($v))$fail();
            if(!is_finite((float)$v)||abs($v)>9000000000000||($money&&($v<0||floor((float)$v)!=(float)$v)))$fail();
            return $v;
        };
        $out=[];$ids=[];$rka=[];
        foreach($nodes as $n){
            if(!is_array($n)||array_diff(array_keys($n),['id','name','type','classification','unit','target','actual','direction','budget','spent','code','reference','operation']))$fail();
            $id=$str($n['id']??'',16);$name=$str($n['name']??'',120);$type=$str($n['type']??'',20);
            if(!preg_match('/^[a-z][a-z0-9_-]{0,15}$/D',$id)||isset($ids[$id])||$name===''||!in_array($type,self::POB_TYPES,true))$fail();
            $class=$str($n['classification']??'',10);$op=$str($n['operation']??'',20);$unit=$str($n['unit']??'',32);$code=$str($n['code']??'',70);$ref=$str($n['reference']??'',64);
            $direction=$str($n['direction']??'higher',10);
            if(!in_array($class,['','IKU','IKD','IKK','other'],true)||($class!==''&&$type!=='indicator')||
                !in_array($op,['','direct','sum','difference','ratio','percent','weighted'],true)||($op!==''&&$type!=='indicator')||
                !in_array($direction,['higher','lower','neutral'],true)||($ref!==''&&!preg_match('/^[a-f0-9]{64}$/D',$ref)))$fail();
            $target=$num($n['target']??null);$actual=$num($n['actual']??null);$budget=$num($n['budget']??null,true);$spent=$num($n['spent']??null,true);
            if(($target!==null||$actual!==null)&&$unit==='')$fail();
            if($type!=='rka'&&($budget!==null||$spent!==null))$fail();
            // Only disjoint RKA line items, never totals at several budget levels.
            if($type==='rka'){
                $normalized=strtolower(preg_replace('/\s+/','',$code));
                if($normalized===''||isset($rka[$normalized]))$fail();
                $rka[$normalized]=true;
            }
            $row=compact('id','name','type','unit','target','actual','direction','budget','spent','code');
            $row['classification']=$class;$row['reference']=$ref;unset($row['operation']);$row['operation']=$op;
            $out[]=$row;$ids[$id]=$row;
        }
        $edges=[];$seen=[];$adj=[];$orders=[];
        foreach($links as $l){
            if(!is_array($l)||array_diff(array_keys($l),['from','to','kind','order','weight','reference']))$fail();
            $from=$str($l['from']??'',16);$to=$str($l['to']??'',16);$kind=$str($l['kind']??'',20);$reference=$str($l['reference']??'',64);
            if(!isset($ids[$from],$ids[$to])||$from===$to||!in_array($kind,self::POB_RELATIONS,true)||($reference!==''&&!preg_match('/^[a-f0-9]{64}$/D',$reference)))$fail();
            $a=$ids[$from]['type'];$b=$ids[$to]['type'];$inter=['program','activity','subactivity'];
            $ok=match($kind){
                'component'=>in_array($a,['variable','indicator'],true)&&$b==='indicator',
                'targets'=>in_array($a,$inter,true)&&in_array($b,['variable','indicator'],true),
                'funds'=>$a==='rka'&&in_array($b,$inter,true),
                'delivers'=>in_array($a,$inter,true)&&$b==='output',
                'contributes'=>in_array($a,['output','outcome','indicator'],true)&&$b==='outcome',
                'benefits'=>in_array($a,['output','outcome'],true)&&$b==='beneficiary',
                'supports'=>in_array($a,['indicator','variable','outcome','program','activity','subactivity'],true)&&in_array($b,['indicator','outcome','program','activity','subactivity'],true),
                default=>false
            };
            $key=$from.'|'.$to.'|'.$kind;if(!$ok||isset($seen[$key]))$fail();
            $order=$l['order']??0;$weight=$num($l['weight']??null);
            if(!is_int($order)||$order<0||$order>48||($weight!==null&&($weight<0||$weight>1)))$fail();
            if($kind==='component'){if($order<1||isset($orders[$to][$order]))$fail();$orders[$to][$order]=true;}
            elseif($order!==0||$weight!==null)$fail();
            $edges[]=compact('from','to','kind','order','weight','reference');$seen[$key]=true;$adj[$from][]=$to;
        }
        $mark=[];$visit=function($id)use(&$visit,&$mark,$adj,$fail){if(($mark[$id]??0)===1)$fail();if(($mark[$id]??0)===2)return;$mark[$id]=1;foreach($adj[$id]??[] as $to)$visit($to);$mark[$id]=2;};
        foreach(array_keys($ids) as $id)$visit($id);
        return ['nodes'=>$out,'links'=>$edges];
    }
    public static function pobPack(array $model):array {
        $m=self::pobClean($model);$notes=[];
        // Separate stable bounded chunks in existing storage contract.
        foreach(array_chunk($m['nodes'],8) as $i=>$chunk)$notes[['question','evidence','analysis'][$i]]=json_encode($chunk,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        foreach(array_chunk($m['links'],24) as $i=>$chunk)$notes[['evaluation','recommendation'][$i]]=json_encode($chunk,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        return self::clean($notes);
    }
    public static function pobUnpack(array $notes):array {
        $m=['nodes'=>[],'links'=>[]];
        foreach(['nodes'=>['question','evidence','analysis'],'links'=>['evaluation','recommendation']] as $part=>$fields)
            foreach($fields as $f)if(($notes[$f]??'')!=='')$m[$part]=array_merge($m[$part],json_decode($notes[$f],true,20,JSON_THROW_ON_ERROR));
        return self::pobClean($m);
    }
    public static function pobAssess(array $model,array $evidence,array $analytical):array {
        $m=self::pobClean($model);$ids=array_column($m['nodes'],null,'id');$refs=array_column($evidence,null,'key');
        // FE06 analytical snapshots may be referenced, but never certify entered values.
        foreach($analytical as $a)$refs[$a['receipt_sha256']]=$a;
        $binding=fn($ref)=>$ref===''?'UNBOUND':(isset($refs[$ref])?'REFERENCE_ONLY':'STALE_REFERENCE');
        $incoming=[];$outgoing=[];$recommend=[];$relations=[];$formula=[];$gaps=[];$budget=[];$total=0;$totalSpent=0;$missingBudget=0;$missingSpent=0;
        foreach($m['links'] as $l){$incoming[$l['to']][]=$l;$outgoing[$l['from']][]=$l;$relations[]=$l+['evidence_status'=>$binding($l['reference']),'contribution'=>'PLANNED_RELATION'];if($binding($l['reference'])!=='REFERENCE_ONLY')$recommend[]=['node'=>$l['to'],'reason'=>'LINK_EVIDENCE_MISSING','detail'=>$l['from'].' → '.$l['to']];}
        $memo=[];$compute=function($id,$field)use(&$compute,&$memo,$ids,$incoming){
            if(isset($memo[$id][$field]))return $memo[$id][$field];
            $n=$ids[$id];$op=$n['operation'];$terms=array_values(array_filter($incoming[$id]??[],fn($l)=>$l['kind']==='component'));usort($terms,fn($a,$b)=>$a['order']<=>$b['order']);
            $ret=function($v,$s)use(&$memo,$id,$field){return $memo[$id][$field]=['value'=>$v,'status'=>$s];};
            if($op==='')return $ret($n[$field],$n[$field]===null?'MISSING_VALUE':'DECLARED_VALUE');
            $arity=count($terms);
            if(($op==='direct'&&$arity!==1)||(in_array($op,['ratio','percent','difference'],true)&&$arity!==2)||(in_array($op,['sum','weighted'],true)&&$arity<1))return $ret(null,'FORMULA_ARITY_HOLD');
            $vals=[];$units=[];$weights=[];
            foreach($terms as $l){$t=$compute($l['from'],$field);if($t['value']===null)return $ret(null,'INPUT_HOLD');$vals[]=$t['value'];$units[]=$ids[$l['from']]['unit'];$weights[]=$l['weight'];}
            if(count(array_unique($units))!==1||$units[0]===''||(in_array($op,['ratio','percent'],true)?$n['unit']!==($op==='percent'?'%':'ratio'):$n['unit']!==$units[0]))return $ret(null,'UNIT_HOLD');
            if(in_array($op,['ratio','percent'],true)&&$vals[1]==0)return $ret(null,'ZERO_DENOMINATOR_HOLD');
            if($op==='weighted'&&(in_array(null,$weights,true)||abs(array_sum($weights)-1)>0.00000001))return $ret(null,'WEIGHT_HOLD');
            $v=match($op){'direct'=>$vals[0],'sum'=>array_sum($vals),'difference'=>$vals[0]-$vals[1],'ratio'=>$vals[0]/$vals[1],'percent'=>100*$vals[0]/$vals[1],'weighted'=>array_sum(array_map(fn($x,$w)=>$x*$w,$vals,$weights))};
            return $memo[$id][$field]=(!is_finite((float)$v)||abs($v)>9000000000000?$ret(null,'RANGE_HOLD'):$ret($v,'DERIVED_FROM_DECLARED_INPUTS'));
        };
        // Follow only explicitly declared contribution edges, not incidental membership.
        $trace=function($id)use($outgoing){$seen=[];$queue=[$id];while($queue){$cur=array_pop($queue);foreach($outgoing[$cur]??[] as $e){if(isset($seen[$e['to']]))continue;$seen[$e['to']]=true;$queue[]=$e['to'];}}return array_keys($seen);};
        foreach($ids as $id=>$n){
            $s=$binding($n['reference']);$t=$compute($id,'target');$a=$compute($id,'actual');
            if($n['operation']!=='')$formula[]=['id'=>$id,'operation'=>$n['operation'],'target'=>$t,'actual'=>$a,'unit'=>$n['unit'],'declared_target'=>$n['target'],'declared_actual'=>$n['actual']];
            $delta=$t['value']!==null&&$a['value']!==null?$a['value']-$t['value']:null;
            $met=$delta===null||$n['direction']==='neutral'?null:($n['direction']==='higher'?$delta>=0:$delta<=0);
            $gaps[$id]=['target'=>$t['value'],'actual'=>$a['value'],'delta'=>$delta,'met'=>$met,'unit'=>$n['unit'],'evidence_status'=>$s,'measurement'=>$a['value']===null?'NOT_OBSERVED':($s==='REFERENCE_ONLY'?'RECORDED_WITH_REFERENCE_UNVERIFIED':'RECORDED_WITHOUT_QUALIFIED_REFERENCE')];
            if(in_array($n['type'],['indicator','variable','output','outcome','beneficiary'],true)&&($delta===null||$s!=='REFERENCE_ONLY'))$recommend[]=['node'=>$id,'reason'=>'QUALIFY_MEASUREMENT','detail'=>'Lengkapi target, realisasi, definisi, periode dan bukti.'];
            if($met===false)$recommend[]=['node'=>$id,'reason'=>'DECLARED_TARGET_GAP','detail'=>'Telusuri penyebab selisih; jangan menyimpulkan dampak anggaran.'];
            if($n['operation']!==''&&($t['value']===null||$a['value']===null))$recommend[]=['node'=>$id,'reason'=>'FORMULA_HOLD','detail'=>'Periksa variabel, satuan, urutan dan bobot formula.'];
            if($n['type']==='rka'){
                $reach=$trace($id);$outcomes=array_values(array_filter($reach,fn($k)=>$ids[$k]['type']==='outcome'));
                $outputs=array_values(array_filter($reach,fn($k)=>$ids[$k]['type']==='output'));
                $beneficiaries=array_values(array_filter($reach,fn($k)=>$ids[$k]['type']==='beneficiary'));
                $absorption=$n['budget']!==null&&$n['budget']>0&&$n['spent']!==null?100*$n['spent']/$n['budget']:null;
                $budget[]=['id'=>$id,'code'=>$n['code'],'planned_idr'=>$n['budget'],'recorded_idr'=>$n['spent'],'absorption_percent'=>$absorption,'outputs'=>$outputs,'outcomes'=>$outcomes,'beneficiaries'=>$beneficiaries,'allocation'=>'UNALLOCATED_NO_ATTRIBUTION','evidence_status'=>$s];
                if($n['budget']===null)$missingBudget++;else $total+=$n['budget'];
                if($n['spent']===null)$missingSpent++;else $totalSpent+=$n['spent'];
                if(!$outputs||!$outcomes||!$beneficiaries||$s!=='REFERENCE_ONLY')$recommend[]=['node'=>$id,'reason'=>'TRACE_BUDGET_CHAIN','detail'=>'Lengkapi RKA, output, outcome, penerima manfaat dan sumber.'];
                if(count($outcomes)>1)$recommend[]=['node'=>$id,'reason'=>'SHARED_BUDGET_NO_ATTRIBUTION','detail'=>'Satu baris RKA terkait beberapa outcome; jangan jumlahkan berulang.'];
                if($n['spent']!==null&&$n['budget']!==null&&$n['spent']>$n['budget'])$recommend[]=['node'=>$id,'reason'=>'DECLARED_OVERSPEND','detail'=>'Rekonsiliasi pagu dan realisasi terhadap dokumen resmi.'];
            }
        }
        foreach($m['links'] as $l)if($l['kind']==='contributes'&&$gaps[$l['from']]['met']===true&&$gaps[$l['to']]['met']===false)$recommend[]=['node'=>$l['to'],'reason'=>'OUTPUT_OUTCOME_GAP','detail'=>'Capaian hulu dicatat memenuhi target, tetapi hilir belum; uji logika intervensi dan faktor lain.'];
        return ['status'=>'DRAFT_UNVERIFIED','semantic_join'=>'HOLD','fiscal_amount'=>'HOLD','causal_effect'=>'HOLD','production_admission'=>false,'planned_relations'=>$relations,'measurements'=>$gaps,'formulas'=>$formula,'budget_lines'=>$budget,'budget_summary'=>['line_count'=>count($budget),'declared_planned_idr'=>$total,'declared_recorded_idr'=>$totalSpent,'missing_planned'=>$missingBudget,'missing_recorded'=>$missingSpent,'status'=>'PARTIAL_DECLARED_LINES_NOT_OFFICIAL_TOTAL'],'recommendations'=>$recommend];
    }
    // FE08: private decision preparation, not delegated approval or institutional workflow.
    public static function decisionClean(array $m):array {
        $bad=static function(){throw new InvalidArgumentException('Isian alternatif atau batas kajian tidak valid.');};
        $str=static function($v,$max)use($bad){if(!is_string($v)||strlen($v)>$max||!preg_match('//u',$v)||preg_match('/[\x00-\x1F\x7F]/',$v))$bad();return trim($v);};
        if(array_diff(array_keys($m),['question','options','preferred','rationale','followup','responsible','due']))$bad();
        $options=$m['options']??[];if(!is_array($options)||!array_is_list($options)||count($options)>4)$bad();
        $out=[];$ids=[];$baseline=0;
        foreach($options as $o){
            if(!is_array($o)||array_diff(array_keys($o),['id','name','kind','benefit','cost','feasibility','risk','mitigation','authority','refs','nodes']))$bad();
            $id=$str($o['id']??'',16);$name=$str($o['name']??'',100);$kind=$str($o['kind']??'',20);
            if(!preg_match('/^[a-z][a-z0-9_-]{0,15}$/D',$id)||isset($ids[$id])||$name===''||!in_array($kind,['baseline','intervention'],true))$bad();
            if($kind==='baseline'&&++$baseline>1)$bad();
            $row=compact('id','name','kind');$ids[$id]=true;
            foreach(['benefit','cost','feasibility','risk','mitigation','authority'] as $f)$row[$f]=$str($o[$f]??'',200);
            foreach(['refs'=>64,'nodes'=>16] as $f=>$len){
                $items=$o[$f]??[];if(!is_array($items)||!array_is_list($items)||count($items)>3)$bad();$vals=[];
                foreach($items as $v){$v=$str($v,$len);if(!preg_match($f==='refs'?'/^[a-f0-9]{64}$/D':'/^[a-z][a-z0-9_-]{0,15}$/D',$v)||in_array($v,$vals,true))$bad();$vals[]=$v;}
                $row[$f]=$vals;
            }
            $out[]=$row;
        }
        $preferred=$str($m['preferred']??'',16);if($preferred!==''&&!isset($ids[$preferred]))$bad();
        $due=$str($m['due']??'',10);if($due!==''&&(!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D',$due,$d)||!checkdate((int)$d[2],(int)$d[3],(int)$d[1])))$bad();
        return ['question'=>$str($m['question']??'',300),'options'=>$out,'preferred'=>$preferred,'rationale'=>$str($m['rationale']??'',400),'followup'=>$str($m['followup']??'',300),'responsible'=>$str($m['responsible']??'',120),'due'=>$due];
    }
    public static function decisionUnpack(array $notes):array {
        $m=($notes['question']??'')===''?[]:json_decode($notes['question'],true,20,JSON_THROW_ON_ERROR);
        $m['options']=[];foreach(['evidence','analysis','evaluation','recommendation'] as $f)if(($notes[$f]??'')!=='')$m['options'][]=json_decode($notes[$f],true,20,JSON_THROW_ON_ERROR);
        $meta=($notes['conclusion']??'')===''?[]:json_decode($notes['conclusion'],true,20,JSON_THROW_ON_ERROR);
        $seal=$meta['prepared']??null;$events=$meta['events']??[];
        if(($seal!==null&&(!is_array($seal)||!preg_match('/^[a-f0-9]{64}$/D',$seal['source_digest']??'')||!is_string($seal['at']??null)))||!is_array($events)||!array_is_list($events)||count($events)>12)throw new RuntimeException('Invalid decision metadata');
        foreach($events as $e)if(!is_array($e)||!in_array($e['action']??'', ['save','prepare','reopen'],true)||!is_string($e['at']??null))throw new RuntimeException('Invalid decision journal');
        return ['model'=>self::decisionClean($m),'prepared'=>$seal,'events'=>$events];
    }
    public static function decisionAssess(array $m,array $pob,array $refs,array $analytics,string $digest,?array $prepared):array {
        $m=self::decisionClean($m);$nodes=array_column($pob['nodes'],null,'id');$available=array_column($refs,null,'key');
        foreach($analytics as $a)$available[$a['receipt_sha256']]=$a;
        $issues=[];$opts=[];$names=[];$baseline=0;$intervention=0;
        foreach($m['options'] as $o){
            $oIssues=[];$name=strtolower(trim($o['name']));if(isset($names[$name]))$issues[]='DUPLICATE_OPTION_NAME';$names[$name]=true;
            if($o['kind']==='baseline')$baseline++;else $intervention++;
            foreach(['benefit','cost','feasibility','risk','mitigation','authority'] as $f)if($o[$f]==='')$oIssues[]='MISSING_'.$f;
            if(!$o['refs'])$oIssues[]='NO_REFERENCE';
            $links=[];foreach($o['refs'] as $r){$found=isset($available[$r]);if(!$found)$oIssues[]='STALE_REFERENCE';$links[]=['key'=>$r,'status'=>$found?'REFERENCE_ONLY':'STALE_REFERENCE'];}
            if(!$o['nodes'])$oIssues[]='NO_PERFORMANCE_NODE';
            $targets=[];foreach($o['nodes'] as $n){$found=isset($nodes[$n])&&in_array($nodes[$n]['type'],['indicator','outcome','output','variable'],true);if(!$found)$oIssues[]='STALE_OR_INELIGIBLE_NODE';$targets[]=['id'=>$n,'name'=>$found?$nodes[$n]['name']:'Unsur tidak tersedia','status'=>$found?'DECLARED_LINK':'HOLD'];}
            $opts[]=['id'=>$o['id'],'issues'=>array_values(array_unique($oIssues)),'references'=>$links,'targets'=>$targets];if($oIssues)$issues[]='OPTION_INCOMPLETE';
        }
        if($baseline!==1||$intervention<1)$issues[]='BASELINE_AND_INTERVENTION_REQUIRED';
        foreach(['question','preferred','rationale','followup','responsible','due'] as $f)if($m[$f]==='')$issues[]='MISSING_'.$f;
        $issues=array_values(array_unique($issues));$ready=!$issues;
        $state=$prepared===null?'DRAFT':(($prepared['source_digest']??'')===$digest&&$ready?'PACKET_PREPARED':'STALE_REVIEW_PACKET');
        return ['state'=>$state,'structurally_ready'=>$ready,'issues'=>$issues,'options'=>$opts,'source_digest'=>$digest,'independent_review'=>'NOT_PERFORMED','decision_authorized'=>false,'semantic_join'=>'HOLD','fiscal_amount'=>'HOLD','causal_effect'=>'HOLD','production_admission'=>false];
    }
    public static function decisionUpdate(array $current,string $action,?array $input,array $pob,array $refs,array $analytics,string $digest):array {
        if(!in_array($action,['save','prepare','reopen'],true))throw new InvalidArgumentException('Invalid action');
        $m=$current['model'];$prepared=$current['prepared'];$events=$current['events'];
        if($action==='save'){$m=self::decisionClean($input??[]);$prepared=null;}
        elseif($action==='prepare'){
            if(!self::decisionAssess($m,$pob,$refs,$analytics,$digest,$prepared)['structurally_ready'])throw new InvalidArgumentException('Lengkapi alternatif, rujukan, sasaran dan tindak lanjut.');
            $prepared=['source_digest'=>$digest,'at'=>gmdate('c')];
        }else $prepared=null;
        $events[]=['action'=>$action,'at'=>gmdate('c')];$events=array_slice($events,-12);
        $notes=[];foreach($m['options'] as $i=>$o)$notes[['evidence','analysis','evaluation','recommendation'][$i]]=json_encode($o,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);unset($m['options']);
        $notes['question']=json_encode($m,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);$notes['conclusion']=json_encode(['prepared'=>$prepared,'events'=>$events],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);return self::clean($notes);
    }
    public static function clean(array $notes):array {
        $out=[];foreach(self::FIELDS as $k){
            $v=$notes[$k]??'';
            if(!is_string($v)||!preg_match('//u',$v)||strlen($v)>($k==='title'?400:8000)||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$v))throw new InvalidArgumentException('Invalid note');
            $out[$k]=$v;
        }return $out;
    }
    public static function empty():array{return ['version'=>0,'updated_at'=>null,'notes'=>self::clean([])];}
    private static function path(string $dir,string $key):string {
        if(!preg_match('/^[a-f0-9]{64}$/D',$key)||is_link($dir))throw new RuntimeException('Invalid draft location');
        return $dir.DIRECTORY_SEPARATOR.$key.'.json';
    }
    private static function readFile(string $file):array {
        if(is_link($file))throw new RuntimeException('Invalid draft file');
        if(!is_file($file))return self::empty();
        if(filesize($file)>65536)throw new RuntimeException('Draft size invalid');
        $d=json_decode((string)file_get_contents($file),true,24,JSON_THROW_ON_ERROR);
        if(!is_array($d)||!is_int($d['version']??null)||$d['version']<1||!is_string($d['updated_at']??null)||!is_array($d['notes']??null))throw new RuntimeException('Draft invalid');
        return ['version'=>$d['version'],'updated_at'=>$d['updated_at'],'notes'=>self::clean($d['notes'])];
    }
    public static function read(string $dir,string $key):array{return self::readFile(self::path($dir,$key));}
    public static function save(string $dir,string $key,int $version,array $notes):array {
        $clean=self::clean($notes);$file=self::path($dir,$key);
        if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('Draft storage unavailable');
        if(is_link($dir)||is_link($file.'.lock'))throw new RuntimeException('Invalid draft storage');
        $lock=fopen($file.'.lock','c+b');if(!$lock)throw new RuntimeException('Draft lock unavailable');
        $tmp=null;
        try{
            if(!flock($lock,LOCK_EX))throw new RuntimeException('Draft lock unavailable');
            $d=self::readFile($file);if($d['version']!==$version)return ['conflict'=>true,'draft'=>$d];
            $d=['version'=>$version+1,'updated_at'=>gmdate('c'),'notes'=>$clean];
            $tmp=tempnam($dir,'draft-');if($tmp===false||$tmp===null)throw new RuntimeException('Draft staging failed');
            $content=json_encode($d,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            if(file_put_contents($tmp,$content)!==strlen($content))throw new RuntimeException('Draft write failed');
            @chmod($tmp,0600);
            // Never delete the previous draft to force an overwrite.
            if(!@rename($tmp,$file))throw new RuntimeException('Draft replacement failed');
            $tmp=null;return ['conflict'=>false,'draft'=>$d];
        }finally{if(is_string($tmp)&&is_file($tmp))@unlink($tmp);flock($lock,LOCK_UN);fclose($lock);}
    }
}
