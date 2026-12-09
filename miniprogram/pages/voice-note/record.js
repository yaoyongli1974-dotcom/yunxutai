var api = require('../../utils/api');
var config = require('../../config');
var auth = require('../../utils/auth');

Page({
  data: {
    archiveId: 0,
    speakerName: '',
    transcript: '',
    recording: false,
    notes: [],
  },
  onLoad: function (options) {
    var id = parseInt(options.archiveId || options.id || '0', 10);
    this.setData({ archiveId: id });
    this.initRecorder();
    if (id > 0) {
      this.loadNotes();
    }
  },
  initRecorder: function () {
    var self = this;
    this.recorder = wx.getRecorderManager();
    this.recorder.onStop(function (res) {
      self.setData({ recording: false });
      if (res && res.tempFilePath) {
        self.uploadAudio(res.tempFilePath, Math.round((res.duration || 0) / 1000));
      }
    });
    this.recorder.onError(function () {
      self.setData({ recording: false });
      wx.showToast({ title: '录音权限未开启', icon: 'none' });
    });
  },
  loadNotes: function () {
    var self = this;
    api.listVoiceNotes(this.data.archiveId).then(function (res) {
      var data = (res && res.data) || res || {};
      self.setData({ notes: data.items || [] });
    }).catch(function () {});
  },
  onSpeakerInput: function (e) { this.setData({ speakerName: e.detail.value }); },
  onTranscriptInput: function (e) { this.setData({ transcript: e.detail.value }); },
  startRecord: function () {
    if (!this.recorder || this.data.archiveId <= 0) return;
    this.setData({ recording: true });
    this.recorder.start({ duration: 180000, format: 'mp3', sampleRate: 16000, numberOfChannels: 1 });
  },
  stopRecord: function () {
    if (this.recorder && this.data.recording) {
      this.recorder.stop();
    }
  },
  uploadAudio: function (filePath, durationSec) {
    var self = this;
    var token = auth.getToken ? auth.getToken() : '';
    wx.uploadFile({
      url: config.BASE_URL + config.API_PREFIX + '/archives/' + self.data.archiveId + '/voice-notes',
      filePath: filePath,
      name: 'audio',
      header: token ? { Authorization: 'Bearer ' + token } : {},
      formData: {
        speaker_name: self.data.speakerName || '家人',
        transcript: self.data.transcript || '',
        duration_sec: String(durationSec || 0),
        trigger_transcribe: '1',
      },
      success: function () {
        wx.showToast({ title: '语音已保存', icon: 'success' });
        self.setData({ transcript: '' });
        self.loadNotes();
      },
      fail: function () {
        wx.showToast({ title: '上传失败', icon: 'none' });
      },
    });
  },
  submitTextOnly: function () {
    var self = this;
    if (!self.data.transcript) {
      wx.showToast({ title: '请先填写文字旁白', icon: 'none' });
      return;
    }
    api.createVoiceNote(self.data.archiveId, {
      speaker_name: self.data.speakerName || '家人',
      transcript: self.data.transcript,
    }).then(function () {
      wx.showToast({ title: '旁白已保存', icon: 'success' });
      self.setData({ transcript: '' });
      self.loadNotes();
    }).catch(function () {
      wx.showToast({ title: '保存失败', icon: 'none' });
    });
  },
});
