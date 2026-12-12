<?php

namespace Database\Seeders;

use App\Models\CatalogGenre;
use App\Models\CatalogInstrument;
use App\Models\CatalogLanguage;
use App\Models\CatalogSecondaryGenre;
use Database\Seeders\Concerns\SeedsMasterEntries;
use Illuminate\Database\Seeder;

class CatalogMasterDataSeeder extends Seeder
{
    use SeedsMasterEntries;

    public function run(): void
    {
        $this->call(CatalogTerritorySeeder::class);
        $this->call(CatalogTimezoneSeeder::class);
        $this->call(CatalogDspSeeder::class);
        // Starter vocabulary for PlesConnect, not a claimed copy of a partner's taxonomy.
        $genres = [
            'pop' => 'Pop', 'rock' => 'Rock', 'alternative' => 'Alternative', 'indie' => 'Indie',
            'hip-hop-rap' => 'Hip-Hop/Rap', 'rnb-soul' => 'R&B/Soul', 'electronic' => 'Electronic',
            'dance' => 'Dance', 'jazz' => 'Jazz', 'blues' => 'Blues', 'classical' => 'Classical',
            'country' => 'Country', 'folk' => 'Folk', 'reggae' => 'Reggae', 'metal' => 'Metal',
            'punk' => 'Punk', 'hardcore' => 'Hardcore', 'dangdut' => 'Dangdut', 'world' => 'World',
            'african' => 'African', 'acid-punk' => 'Acid punk', 'soundtrack' => 'Soundtrack',
        ];
        $languages = [
            'id' => 'Indonesian', 'en' => 'English', 'jv' => 'Javanese', 'su' => 'Sundanese',
            'ms' => 'Malay', 'ar' => 'Arabic', 'zh' => 'Chinese', 'ja' => 'Japanese',
            'ko' => 'Korean', 'hi' => 'Hindi', 'es' => 'Spanish', 'fr' => 'French',
            'de' => 'German', 'it' => 'Italian', 'pt' => 'Portuguese', 'th' => 'Thai',
        ];
        // Starter entries keep their codes; the ONErpm lists are added around them.
        $this->seedMasterEntries(CatalogGenre::class, $genres);
        $this->seedMasterEntries(CatalogGenre::class, $this->onerpmList('album.main_genres'), 100);
        $this->seedMasterEntries(CatalogSecondaryGenre::class, $this->onerpmList('album.secondary_genres'));
        $this->seedMasterEntries(CatalogLanguage::class, $languages);
        $this->seedMasterEntries(CatalogLanguage::class, $this->onerpmList('album.languages'), 100);
        $this->seedMasterEntries(CatalogInstrument::class, [
            'vocals' => 'Vocals', 'backing_vocals' => 'Backing Vocals', 'guitar' => 'Guitar', 'bass' => 'Bass',
            'drums' => 'Drums', 'keyboards' => 'Keyboards', 'piano' => 'Piano', 'synthesizer' => 'Synthesizer',
            'strings' => 'Strings', 'brass' => 'Brass', 'percussion' => 'Percussion', 'programming' => 'Programming',
        ]);
        $this->seedMasterEntries(CatalogInstrument::class, $this->onerpmList('track.musician_instruments'), 100);
    }
}
