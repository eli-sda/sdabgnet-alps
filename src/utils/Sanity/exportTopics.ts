// Експортира всички теми (topic) от Sanity заедно с броя видеа и плейлисти,
// които ги използват. Ползва се, за да се преизползват съществуващите теми при
// генериране на нови описания, вместо да се създават близки дубликати (иначе
// комбобоксът с теми във Видеотеката става твърде дълъг).
//
// Изтегля `topics.json`, който се слага в `tmp/YouTubeVideoData/`.

import { saveAs } from 'file-saver';

import { client } from './constants';

type TopicDocument = {
  _id: string;
  title?: string | null;
};

type TopicsResponse = {
  topics: TopicDocument[];
  videoTopicIds: (string | null)[];
  playlistTopicIds: (string | null)[];
};

export type TopicUsage = {
  title: string;
  videos: number;
  playlists: number;
  _id: string;
};

// Темите се вземат заедно с референциите от видеата и плейлистите, за да се
// преброи използването с една заявка.
const TOPICS_QUERY = `{
  "topics": *[_type == "topic"] | order(lower(title) asc) { _id, title },
  "videoTopicIds": *[
    _type == "link"
    && type == "video"
    && isResource != true
  ].topics[]._ref,
  "playlistTopicIds": *[
    (_type == "playlist"
      && (type == "video" || type == "video-book")
      && isResource != true)
    || (_type == "link"
      && type == "playlist"
      && isResource != true)
  ].topics[]._ref
}`;

const countById = (ids: (string | null)[]): Map<string, number> => {
  const counts = new Map<string, number>();

  for (const id of ids) {
    if (!id) continue;
    counts.set(id, (counts.get(id) ?? 0) + 1);
  }

  return counts;
};

export async function exportTopics(): Promise<void> {
  console.log('Starting export of topics...');

  try {
    const { topics, videoTopicIds, playlistTopicIds } =
      await client.fetch<TopicsResponse>(TOPICS_QUERY);

    const videoCounts = countById(videoTopicIds);
    const playlistCounts = countById(playlistTopicIds);

    const rows: TopicUsage[] = topics
      .map((topic) => ({
        title: topic.title?.trim() ?? '',
        videos: videoCounts.get(topic._id) ?? 0,
        playlists: playlistCounts.get(topic._id) ?? 0,
        _id: topic._id
      }))
      .filter((topic) => topic.title)
      .sort((a, b) => a.title.localeCompare(b.title, 'bg'));

    const used = rows.filter((topic) => topic.videos + topic.playlists > 0);

    console.log(`\n📚 Теми в Sanity: ${rows.length}`);
    console.log(`   - използвани (показват се във филтъра): ${used.length}`);
    console.log(`   - неизползвани: ${rows.length - used.length}`);

    console.log('\nИзползвани теми:');
    console.log(used.map((topic) => topic.title).join(', ') || '(няма)');

    console.table(
      rows.map((topic) => ({
        тема: topic.title,
        видеа: topic.videos,
        плейлисти: topic.playlists
      }))
    );

    saveAs(
      new Blob([JSON.stringify(rows, null, 2)], {
        type: 'application/json;charset=utf-8'
      }),
      'topics.json'
    );

    console.log(
      '\n💾 Изтеглен файл "topics.json" — сложи го в tmp/YouTubeVideoData/.'
    );
  } catch (error) {
    console.error('❌ Error in exportTopics:', error);
  }
}
